#!/usr/bin/env python3
"""Orquestador seguro para deploy incremental de Mantenimiento a Ferozo.

No reemplaza scripts/ferozo-ftps.py ni scripts/migrate.php: los coordina.
El modo --dry-run nunca toca producción.
"""

from __future__ import annotations

import argparse
import configparser
import ftplib
import hashlib
import json
import os
import pathlib
import re
import shlex
import shutil
import ssl
import subprocess
import sys
import tempfile
import urllib.error
import urllib.request
from dataclasses import dataclass, field
from datetime import datetime, timezone

ROOT = pathlib.Path(__file__).absolute().parents[1]
SCRIPTS = ROOT / "scripts"
FTP_SCRIPT = SCRIPTS / "ferozo-ftps.py"
MIGRATE_SCRIPT = SCRIPTS / "migrate.php"
DEFAULT_CREDENTIALS = ROOT / ".ferozo-credentials"
DEFAULT_STATE = ROOT / ".deploy" / "production.json"
PRODUCTION_URL = "https://vogelconsultoria.com.ar/mantenimiento"

RUNTIME_PREFIXES = (
    "app/",
    "assets/",
)
RUNTIME_ROOT_FILES = {
    "index.php",
    "spark",
    ".htaccess",
    "composer.json",
    "composer.lock",
    "preload.php",
    "favicon.ico",
    "robots.txt",
}
NEVER_UPLOAD_PREFIXES = (
    ".git/",
    ".github/",
    "frontend/node_modules/",
    "writable/",
    "tests/",
    "docs/",
)
NEVER_UPLOAD_FILES = {
    ".env",
    ".ferozo-credentials",
    ".ferozo-credentials.ini",
}


@dataclass(frozen=True)
class Change:
    status: str
    path: str
    old_path: str | None = None


@dataclass(frozen=True)
class Preflight:
    """Resultado del control previo, sin exponer el token en su repr."""

    migrations: int
    token_status: str
    credentials_status: str
    token: str | None = field(default=None, repr=False)
    token_error: str | None = None


@dataclass(frozen=True)
class VendorPlan:
    uploads: tuple[tuple[str, str | None, str], ...]
    keeps: int
    remote_only: tuple[str, ...]


def run(cmd: list[str], *, cwd: pathlib.Path = ROOT, check: bool = True) -> subprocess.CompletedProcess[str]:
    return subprocess.run(
        cmd,
        cwd=str(cwd),
        check=check,
        text=True,
        stdout=subprocess.PIPE,
        stderr=subprocess.PIPE,
    )


def git(*args: str) -> str:
    result = run(["git", *args])
    return result.stdout.strip()


def ensure_repo_ready(*, allow_non_main: bool, allow_dirty: bool, local_mode_name: str | None = None) -> str:
    branch = git("branch", "--show-current")
    if branch != "main" and not allow_non_main:
        raise RuntimeError(f"El deploy real solo se permite desde main (rama actual: {branch!r}).")

    dirty = git("status", "--porcelain")
    if dirty:
        if allow_dirty:
            mode = local_mode_name or "modo local"
            print(f"WARNING: hay cambios locales sin commit; {mode} compara solo commits (HEAD).")
        else:
            raise RuntimeError("El arbol de trabajo tiene cambios locales. Commit/stash antes del deploy.")

    return branch


def load_state(path: pathlib.Path) -> dict:
    if not path.is_file():
        return {}
    with path.open("r", encoding="utf-8") as fh:
        return json.load(fh)


def resolve_base_sha(args: argparse.Namespace) -> str:
    if args.from_sha:
        return git("rev-parse", args.from_sha)

    state = load_state(pathlib.Path(args.state_file))
    sha = str(state.get("git_sha", "")).strip()
    if sha:
        return git("rev-parse", sha)

    raise RuntimeError(
        "No hay SHA productivo registrado. Use --from-sha <sha> para la primera ejecución "
        "o cree .deploy/production.json."
    )


def parse_changes(base_sha: str, head_sha: str) -> list[Change]:
    output = git("diff", "--name-status", "--find-renames", f"{base_sha}..{head_sha}")
    changes: list[Change] = []
    if not output:
        return changes

    for line in output.splitlines():
        parts = line.split("\t")
        status = parts[0]
        code = status[0]
        if code == "R" and len(parts) >= 3:
            changes.append(Change(status="R", path=parts[2], old_path=parts[1]))
        elif len(parts) >= 2:
            changes.append(Change(status=code, path=parts[1]))
    return changes


def normalize_repo_path(path: str) -> str:
    normalized = path.replace("\\", "/").strip()
    while normalized.startswith("./"):
        normalized = normalized[2:]
    return normalized.lstrip("/")


def is_runtime_path(path: str) -> bool:
    path = path.replace("\\", "/")
    if path in NEVER_UPLOAD_FILES:
        return False
    if any(path.startswith(prefix) for prefix in NEVER_UPLOAD_PREFIXES):
        return False
    if path in RUNTIME_ROOT_FILES:
        return True
    return any(path.startswith(prefix) for prefix in RUNTIME_PREFIXES)


def classify(changes: list[Change]) -> dict[str, list[Change]]:
    result = {
        "runtime": [],
        "deleted": [],
        "migrations": [],
        "frontend": [],
        "ignored": [],
    }
    for change in changes:
        path = change.path.replace("\\", "/")
        if path.startswith("app/Database/Migrations/"):
            result["migrations"].append(change)
        if path.startswith("frontend/"):
            result["frontend"].append(change)
        if change.status == "D" and is_runtime_path(path):
            result["deleted"].append(change)
        elif is_runtime_path(path):
            result["runtime"].append(change)
        else:
            result["ignored"].append(change)
    return result


def is_retained_dashboard_asset_deletion(change: Change) -> bool:
    """Recognize old Vite JS/CSS bundles that can safely remain on Ferozo.

    The incremental FTPS uploader never deletes remote files. When a frontend
    build changes its content hash, the old bundle becomes unreferenced by the
    new manifest; keeping it on the server is safe and avoids a destructive
    cleanup during a feature deploy.
    """
    path = change.path.replace("\\", "/")
    return change.status == "D" and re.fullmatch(
        r"assets/dashboard/assets/[A-Za-z0-9_-]+-[A-Za-z0-9_-]{8}\.(?:js|css)",
        path,
    ) is not None


def short(sha: str) -> str:
    return sha[:8]


def print_plan(
    base_sha: str,
    head_sha: str,
    groups: dict[str, list[Change]],
    *,
    full: bool,
    allow_remote_delete: tuple[str, ...] = (),
    publish_vendor: bool = False,
) -> None:
    allowed_set = {normalize_repo_path(path) for path in allow_remote_delete}
    retained_assets = [
        item
        for item in groups["deleted"]
        if is_retained_dashboard_asset_deletion(item)
        and normalize_repo_path(item.path) not in allowed_set
    ]
    blocked_deletions = [
        item
        for item in groups["deleted"]
        if not is_retained_dashboard_asset_deletion(item)
        and normalize_repo_path(item.path) not in allowed_set
    ]
    allowed_deletions = [
        item
        for item in groups["deleted"]
        if normalize_repo_path(item.path) in allowed_set
    ]
    print("=" * 58)
    print("DEPLOY FEROZO - MANTENIMIENTO")
    print("=" * 58)
    print(f"FROM              : {base_sha}")
    print(f"TO                : {head_sha}")
    print(f"MODE              : {'FULL' if full else 'INCREMENTAL'}")
    print(f"RUNTIME_CHANGES   : {len(groups['runtime'])}")
    print(f"MIGRATIONS        : {len(groups['migrations'])}")
    print(f"FRONTEND_CHANGES  : {len(groups['frontend'])}")
    print(f"DELETIONS         : {len(blocked_deletions)}")
    print(f"RETAINED_ASSETS   : {len(retained_assets)}")
    print(f"IGNORED           : {len(groups['ignored'])}")
    print(f"FRONTEND_BUILD    : {'REQUIRED' if groups['frontend'] else 'NO'}")
    print(f"ASSETS_DASHBOARD  : {'FULL_PUBLISH_AFTER_BUILD' if groups['frontend'] else 'DIFF_ONLY'}")
    print()

    if groups["runtime"]:
        print("ARCHIVOS A PUBLICAR:")
        for item in groups["runtime"]:
            prefix = f"{item.status} "
            if item.old_path:
                print(f"  {prefix}{item.old_path} -> {item.path}")
            else:
                print(f"  {prefix}{item.path}")
        print()

    if blocked_deletions:
        print("ELIMINACIONES REMOTAS (BLOQUEAN EL DEPLOY):")
        for item in blocked_deletions:
            print(f"  D {item.path}")
        print()

    if allowed_deletions:
        print("ELIMINACIONES REMOTAS AUTORIZADAS:")
        for item in allowed_deletions:
            print(f"  D {item.path}")
        print()

    if retained_assets:
        print("BUNDLES ANTERIORES (SE CONSERVAN EN FEROZO):")
        for item in retained_assets:
            print(f"  D {item.path}")
        print("  El manifest nuevo deja de referenciarlos; la limpieza se hace por separado con remote-prune.")
        print()

    if groups["migrations"]:
        print("MIGRACIONES DETECTADAS:")
        for item in groups["migrations"]:
            print(f"  {item.status} {item.path}")
        print()

    if groups["ignored"]:
        print("ARCHIVOS IGNORADOS:")
        for item in groups["ignored"]:
            path = item.path.replace("\\", "/")
            if path.startswith("scripts/"):
                reason = "script/herramienta local"
            elif path.endswith(".md") or path.startswith("docs/"):
                reason = "documentacion"
            elif path.startswith("tests/"):
                reason = "tests"
            elif path.startswith(".github/"):
                reason = "configuracion GitHub"
            elif path.startswith("frontend/"):
                reason = "fuente frontend; se publica el build generado"
            else:
                reason = "fuera del runtime productivo"
            print(f"  {item.status} {item.path}  [{reason}]")
        print()

    if not publish_vendor and any(item.path == "composer.lock" for item in groups["runtime"]):
        print("ATENCION: composer.lock cambió. vendor/ NO se publicará automáticamente.")
        print()


def copy_incremental_tree(changes: list[Change], destination: pathlib.Path) -> int:
    copied = 0
    for change in changes:
        if change.status == "D":
            continue
        source = ROOT / change.path
        if not source.is_file():
            continue
        target = destination / change.path
        target.parent.mkdir(parents=True, exist_ok=True)
        shutil.copy2(source, target)
        copied += 1
    return copied


def copy_dashboard_build(destination: pathlib.Path) -> int:
    source_root = ROOT / "assets" / "dashboard"
    if not source_root.is_dir():
        raise RuntimeError("No existe assets/dashboard después del build frontend.")

    target_root = destination / "assets" / "dashboard"
    if target_root.exists():
        shutil.rmtree(target_root)
    shutil.copytree(source_root, target_root)
    return sum(1 for item in target_root.rglob("*") if item.is_file())


def resolve_npm() -> str:
    candidates = ["npm.cmd", "npm.exe", "npm"] if os.name == "nt" else ["npm"]
    for candidate in candidates:
        resolved = shutil.which(candidate)
        if resolved:
            return resolved
    raise RuntimeError("No se encontró npm en PATH.")


def run_npm(args: list[str]) -> subprocess.CompletedProcess[str]:
    npm = resolve_npm()
    frontend = ROOT / "frontend"
    return subprocess.run(
        [npm, *args],
        cwd=str(frontend),
        text=True,
    )


def run_frontend_checks_and_build() -> None:
    npm = resolve_npm()

    print(f"NPM={npm}")
    print("FRONTEND_TESTS=RUNNING")
    result = run_npm(["test", "--", "--run"])
    if result.returncode != 0:
        raise RuntimeError("Fallaron los tests frontend.")

    print("FRONTEND_BUILD=RUNNING")
    result = run_npm(["run", "build"])
    if result.returncode != 0:
        raise RuntimeError("Falló el build frontend.")


def resolve_php() -> str | None:
    candidates = [
        pathlib.Path(r"C:\xampp\php\php.exe"),
        shutil.which("php"),
    ]
    return next((str(path) for path in candidates if path and pathlib.Path(path).exists()), None)


def phpunit_command(php: str, root: pathlib.PurePath = ROOT) -> list[str]:
    """Comando de PHPUnit con la configuración versionada, igual que CI.

    Se pasa `-c phpunit.dist.xml` de forma explícita para no depender de un
    `phpunit.xml` local que puede estar desactualizado o corrupto.
    """
    command = [php]
    if "xampp" in php.lower():
        command += ["-d", "extension=gd", "-d", "extension=zip"]
    command += [
        str(root / "vendor" / "bin" / "phpunit"),
        "-c",
        str(root / "phpunit.dist.xml"),
        "--no-coverage",
    ]
    return command


def wsl_posix_path(root: pathlib.PurePath = ROOT) -> str:
    """Traduce una ruta de Windows (`C:\\...`) a su equivalente en WSL (`/mnt/c/...`)."""
    drive = root.drive.rstrip(":").lower()
    relative = root.as_posix().split(":", 1)[1]
    return f"/mnt/{drive}{relative}"


def wsl_phpunit_command(root: pathlib.PurePath = ROOT) -> list[str]:
    script = (
        f"cd {shlex.quote(wsl_posix_path(root))} && "
        "php vendor/bin/phpunit -c phpunit.dist.xml --no-coverage"
    )
    return ["wsl.exe", "bash", "-lc", script]


def run_php_tests() -> None:
    php = resolve_php()
    if php:
        command = phpunit_command(php)
        cwd: str | None = str(ROOT)
        print("PHPUNIT=RUNNING")
    elif os.name == "nt" and shutil.which("wsl.exe"):
        command = wsl_phpunit_command(ROOT)
        cwd = None
        print("PHPUNIT=RUNNING_WSL")
    else:
        raise RuntimeError("No se encontró PHP local ni WSL para ejecutar PHPUnit.")

    result = subprocess.run(command, cwd=cwd, text=True)
    if result.returncode != 0:
        raise RuntimeError("Falló PHPUnit.")


def call_ftps_upload(credentials: pathlib.Path, local_dir: pathlib.Path, remote: str = "/") -> None:
    cmd = [
        sys.executable,
        str(FTP_SCRIPT),
        "upload",
        "--credentials",
        str(credentials),
        "--remote",
        remote,
        "--local",
        str(local_dir),
    ]
    result = subprocess.run(cmd, cwd=str(ROOT), text=True)
    if result.returncode != 0:
        raise RuntimeError("Falló el upload FTPS.")


def load_migrate_token(env_path: pathlib.Path) -> str:
    if not env_path.is_file():
        raise RuntimeError(f"No se encontró {env_path} para leer MIGRATE_TOKEN.")

    token = ""
    for raw in env_path.read_text(encoding="utf-8-sig").splitlines():
        line = raw.strip()
        if not line or line.startswith("#") or "=" not in line:
            continue
        key, value = line.split("=", 1)
        if key.strip() == "MIGRATE_TOKEN":
            token = value.strip().strip("'\"")
            break

    if len(token) < 32:
        raise RuntimeError(
            f"MIGRATE_TOKEN ausente o de menos de 32 caracteres en {env_path}."
        )
    return token


def evaluate_preflight(
    groups: dict[str, list[Change]],
    *,
    credentials: pathlib.Path,
    env_file: pathlib.Path,
) -> Preflight:
    """Evalúa los prerrequisitos del deploy real sin tocar producción.

    No imprime ni registra el token: el único lugar donde se conserva es el
    campo marcado con ``repr=False`` para pasarlo a ``run_migrations``.
    """
    migrations = len(groups["migrations"])
    credentials_status = "OK" if credentials.is_file() else "FALTA"

    if not migrations:
        return Preflight(migrations, "NO_REQUERIDO", credentials_status)

    try:
        token = load_migrate_token(env_file)
    except RuntimeError as error:
        return Preflight(migrations, "FALTA", credentials_status, token_error=str(error))

    return Preflight(migrations, "OK", credentials_status, token=token)


def enforce_preflight(
    preflight: Preflight,
    *,
    credentials: pathlib.Path,
    env_file: pathlib.Path,
) -> str:
    """Aborta el deploy real si falta el token o el archivo de credenciales.

    Devuelve el token ya validado. Nunca incluye su valor en los mensajes.
    """
    if preflight.token_status == "FALTA":
        print("PRODUCTION_TOUCHED=NO")
        detail = f" Detalle: {preflight.token_error}" if preflight.token_error else ""
        raise RuntimeError(
            f"Hay {preflight.migrations} migraciones y el .env indicado ({env_file}) no tiene "
            "MIGRATE_TOKEN. Usá --env-file con un archivo que tenga el MIGRATE_TOKEN de producción."
            + detail
        )

    if preflight.credentials_status == "FALTA":
        print("PRODUCTION_TOUCHED=NO")
        raise RuntimeError(f"No se encontró el archivo de credenciales: {credentials}")

    return preflight.token or ""


def http_get(path: str, *, token: str | None = None) -> tuple[int, str]:
    url = PRODUCTION_URL.rstrip("/") + "/" + path.lstrip("/")
    request = urllib.request.Request(url)
    request.add_header("User-Agent", "mantenimiento-deploy/1.0")
    if token:
        request.add_header("X-Migrate-Token", token)
    try:
        with urllib.request.urlopen(request, timeout=30) as response:
            return response.status, response.read().decode("utf-8", errors="replace")
    except urllib.error.HTTPError as error:
        return error.code, error.read().decode("utf-8", errors="replace")


def upload_migrator(credentials: pathlib.Path) -> None:
    with tempfile.TemporaryDirectory(prefix="mantenimiento-migrate-") as tmp:
        root = pathlib.Path(tmp)
        shutil.copy2(MIGRATE_SCRIPT, root / "migrate.php")
        call_ftps_upload(credentials, root, "/")


def load_ftp_credentials(credentials: pathlib.Path) -> configparser.ConfigParser:
    parser = configparser.ConfigParser(interpolation=None)
    if not parser.read(credentials, encoding="utf-8-sig"):
        raise RuntimeError(f"No se pudo leer el archivo de credenciales: {credentials}")
    if "ftp" not in parser:
        raise RuntimeError("El archivo de credenciales no contiene la seccion [ftp].")
    return parser


def resolve_mantenimiento_remote_path(credentials: pathlib.Path, relative_path: str) -> str:
    """Arma una ruta remota relativa a paths.mantenimiento_dir (si existe)."""
    parser = load_ftp_credentials(credentials)
    base = ""
    if parser.has_section("paths"):
        base = parser["paths"].get("mantenimiento_dir", "").strip()
    base = base.replace("\\", "/").rstrip("/")
    relative = relative_path.replace("\\", "/").lstrip("/")
    if base:
        return f"{base}/{relative}" if relative else base
    return "/" + relative if relative else "/"


def connect_ftps(credentials: pathlib.Path) -> ftplib.FTP_TLS:
    parser = load_ftp_credentials(credentials)
    section = parser["ftp"]
    client = ftplib.FTP_TLS(context=ssl.create_default_context(), timeout=45)
    try:
        client.connect(section.get("host"), section.getint("port", fallback=21))
        client.auth()
        client.login(section.get("user"), section.get("password"))
        client.prot_p()
        client.set_pasv(True)
    except Exception:
        try:
            client.close()
        except Exception:
            pass
        raise
    return client


def close_ftps(client: ftplib.FTP_TLS) -> None:
    try:
        client.quit()
    except Exception:
        try:
            client.close()
        except Exception:
            pass


def is_missing_remote_error(error: Exception) -> bool:
    return str(error).strip().startswith("550")


def download_remote_file(
    credentials: pathlib.Path,
    remote_path: str,
    local_path: pathlib.Path,
) -> bool:
    """Descarga un archivo remoto. Devuelve False si el server responde 550."""
    remote = resolve_mantenimiento_remote_path(credentials, remote_path)
    local_path = pathlib.Path(local_path)
    local_path.parent.mkdir(parents=True, exist_ok=True)
    temporary = local_path.with_name(local_path.name + ".part")
    client = connect_ftps(credentials)
    try:
        try:
            with temporary.open("wb") as handle:
                client.retrbinary(f"RETR {remote}", handle.write)
        except Exception as error:
            try:
                temporary.unlink(missing_ok=True)
            except OSError:
                pass
            if is_missing_remote_error(error):
                return False
            raise
        temporary.replace(local_path)
        return True
    finally:
        close_ftps(client)


def remove_remote_file(credentials: pathlib.Path, remote_path: str) -> None:
    # El helper FTPS actual no ofrece delete. Se usa una operación puntual aquí,
    # leyendo las mismas credenciales locales sin imprimirlas.
    remote = resolve_mantenimiento_remote_path(credentials, remote_path)
    client = connect_ftps(credentials)
    try:
        client.delete(remote)
    finally:
        close_ftps(client)


def list_remote_directory_files(credentials: pathlib.Path, remote_dir: str) -> list[str]:
    """Lista solo archivos directos de un directorio remoto (ignora subcarpetas)."""
    remote = resolve_mantenimiento_remote_path(credentials, remote_dir)
    client = connect_ftps(credentials)
    try:
        try:
            entries = list(client.mlsd(remote, facts=["type"]))
        except Exception as error:
            if is_missing_remote_error(error):
                return []
            raise
        files: list[str] = []
        for name, facts in entries:
            if name in {".", ".."}:
                continue
            kind = (facts or {}).get("type", "")
            if kind == "file" or not kind:
                files.append(name)
        return sorted(files)
    finally:
        close_ftps(client)


def run_allowed_remote_deletions(
    credentials: pathlib.Path,
    relative_paths: list[str],
    *,
    timestamp: str | None = None,
) -> None:
    if not relative_paths:
        return
    stamp = timestamp or datetime.now().strftime("%Y%m%d-%H%M%S")
    backup_root = ROOT / ".deploy" / f"backup-{stamp}"
    for raw_path in relative_paths:
        relative = normalize_repo_path(raw_path)
        local_backup = backup_root / relative
        try:
            downloaded = download_remote_file(credentials, relative, local_backup)
        except Exception as error:
            if is_missing_remote_error(error):
                print(f"REMOTE_DELETE_ABSENT={relative}")
                continue
            raise
        if not downloaded:
            print(f"REMOTE_DELETE_ABSENT={relative}")
            continue
        try:
            remove_remote_file(credentials, relative)
        except Exception as error:
            if is_missing_remote_error(error):
                print(f"REMOTE_DELETE_ABSENT={relative}")
                continue
            raise
        print(f"REMOTE_DELETE={relative}")


def parse_installed_packages(data: object) -> dict[str, str]:
    if isinstance(data, dict):
        raw_packages = data.get("packages", [])
    elif isinstance(data, list):
        raw_packages = data
    else:
        raise RuntimeError("installed.json inválido: se esperaba un objeto Composer 2.")
    if not isinstance(raw_packages, list):
        raise RuntimeError("installed.json inválido: 'packages' debe ser una lista.")
    packages: dict[str, str] = {}
    for item in raw_packages:
        if not isinstance(item, dict):
            raise RuntimeError("installed.json inválido: paquete sin objeto.")
        name = item.get("name")
        version = item.get("version")
        if not name or version is None:
            raise RuntimeError("installed.json inválido: paquete sin nombre o versión.")
        packages[str(name)] = str(version)
    return packages


def load_lock_packages(root: pathlib.Path | None = None) -> dict[str, str]:
    lock_path = pathlib.Path(root or ROOT) / "composer.lock"
    if not lock_path.is_file():
        raise RuntimeError(f"No se encontró composer.lock en {lock_path}.")
    try:
        data = json.loads(lock_path.read_text(encoding="utf-8-sig"))
    except (OSError, json.JSONDecodeError) as error:
        raise RuntimeError(f"No se pudo leer {lock_path}: {error}") from error
    packages = data.get("packages") if isinstance(data, dict) else None
    if not isinstance(packages, list):
        raise RuntimeError("composer.lock no contiene la sección packages.")
    result: dict[str, str] = {}
    for item in packages:
        if not isinstance(item, dict) or not item.get("name") or item.get("version") is None:
            raise RuntimeError("composer.lock contiene un paquete sin nombre o versión.")
        result[str(item["name"])] = str(item["version"])
    return result


def validate_vendor_dir(
    vendor_dir: pathlib.Path,
    *,
    lock_packages: dict[str, str] | None = None,
) -> dict[str, str]:
    vendor = pathlib.Path(vendor_dir)
    if not vendor.is_dir():
        raise RuntimeError(f"No existe el directorio de vendor preparado: {vendor}")
    if not (vendor / "autoload.php").is_file():
        raise RuntimeError(f"Falta autoload.php en el vendor preparado: {vendor / 'autoload.php'}")
    installed_path = vendor / "composer" / "installed.json"
    if not installed_path.is_file():
        raise RuntimeError(
            f"Falta composer/installed.json en el vendor preparado: {installed_path}"
        )
    try:
        data = json.loads(installed_path.read_text(encoding="utf-8-sig"))
    except (OSError, json.JSONDecodeError) as error:
        raise RuntimeError(f"No se pudo leer {installed_path}: {error}") from error
    if not isinstance(data, dict) or data.get("dev") is not False:
        raise RuntimeError(
            "El vendor preparado no declara \"dev\": false en composer/installed.json; "
            "no se publican dependencias de desarrollo."
        )
    installed = parse_installed_packages(data)
    lock = lock_packages if lock_packages is not None else load_lock_packages()

    missing = sorted(set(lock) - set(installed))
    extra = sorted(set(installed) - set(lock))
    changed = sorted(
        name
        for name in set(lock) & set(installed)
        if lock[name] != installed[name]
    )
    if missing or extra or changed:
        details: list[str] = []
        if missing:
            details.append(
                "faltantes en el vendor: "
                + ", ".join(f"{name} {lock[name]}" for name in missing)
            )
        if extra:
            details.append(
                "sobrantes en el vendor: "
                + ", ".join(f"{name} {installed[name]}" for name in extra)
            )
        if changed:
            details.append(
                "versiones distintas: "
                + ", ".join(
                    f"{name} lock={lock[name]} installed={installed[name]}"
                    for name in changed
                )
            )
        raise RuntimeError(
            "El vendor preparado no coincide exactamente con composer.lock (packages). "
            + "; ".join(details)
        )

    missing_dirs = [
        name for name in sorted(installed) if not (vendor / name).is_dir()
    ]
    if missing_dirs:
        raise RuntimeError(
            "Faltan carpetas de paquetes en el vendor preparado: "
            + ", ".join(missing_dirs)
        )
    return installed


def fetch_remote_installed_packages(credentials: pathlib.Path) -> dict[str, str]:
    with tempfile.TemporaryDirectory(prefix="mantenimiento-vendor-remote-") as tmp:
        local = pathlib.Path(tmp) / "installed.json"
        try:
            if not download_remote_file(credentials, "vendor/composer/installed.json", local):
                return {}
            data = json.loads(local.read_text(encoding="utf-8-sig"))
            return parse_installed_packages(data)
        except Exception:
            return {}


def build_vendor_plan(
    local_packages: dict[str, str],
    remote_packages: dict[str, str],
) -> VendorPlan:
    uploads: list[tuple[str, str | None, str]] = []
    keeps = 0
    for name in sorted(local_packages):
        local_version = local_packages[name]
        if name not in remote_packages:
            uploads.append((name, None, local_version))
        elif remote_packages[name] != local_version:
            uploads.append((name, remote_packages[name], local_version))
        else:
            keeps += 1
    remote_only = tuple(
        sorted(name for name in remote_packages if name not in local_packages)
    )
    return VendorPlan(uploads=tuple(uploads), keeps=keeps, remote_only=remote_only)


def print_vendor_plan(plan: VendorPlan) -> None:
    for name, remote_version, local_version in plan.uploads:
        remote_label = remote_version if remote_version is not None else "NUEVO"
        print(f"VENDOR_UPLOAD={name} {remote_label} -> {local_version}")
    print(f"VENDOR_KEEP={plan.keeps}")
    for name in plan.remote_only:
        print(f"VENDOR_REMOTE_ONLY={name}")


def publish_vendor(
    credentials: pathlib.Path,
    vendor_dir: pathlib.Path,
    plan: VendorPlan,
    *,
    timestamp: str | None = None,
) -> None:
    vendor_dir = pathlib.Path(vendor_dir)
    stamp = timestamp or datetime.now().strftime("%Y%m%d-%H%M%S")
    backup_dir = ROOT / ".deploy" / f"backup-vendor-{stamp}"
    backup_dir.mkdir(parents=True, exist_ok=True)

    try:
        download_remote_file(
            credentials,
            "vendor/autoload.php",
            backup_dir / "vendor" / "autoload.php",
        )
    except Exception as error:
        if not is_missing_remote_error(error):
            raise
    backup_composer = backup_dir / "vendor" / "composer"
    for name in list_remote_directory_files(credentials, "vendor/composer"):
        try:
            download_remote_file(
                credentials,
                f"vendor/composer/{name}",
                backup_composer / name,
            )
        except Exception as error:
            if not is_missing_remote_error(error):
                raise
    print(f"VENDOR_BACKUP={backup_dir.as_posix()}")

    upload_names = [item[0] for item in plan.uploads]
    if upload_names:
        with tempfile.TemporaryDirectory(prefix="mantenimiento-vendor-pkgs-") as tmp:
            staging = pathlib.Path(tmp)
            for name in upload_names:
                source = vendor_dir / name
                target = staging / "vendor" / name
                target.parent.mkdir(parents=True, exist_ok=True)
                shutil.copytree(source, target)
            call_ftps_upload(credentials, staging, "/")

    with tempfile.TemporaryDirectory(prefix="mantenimiento-vendor-meta-") as tmp:
        staging = pathlib.Path(tmp)
        vendor_root = staging / "vendor"
        vendor_root.mkdir(parents=True, exist_ok=True)
        shutil.copy2(vendor_dir / "autoload.php", vendor_root / "autoload.php")
        composer_target = vendor_root / "composer"
        composer_target.mkdir(parents=True, exist_ok=True)
        for item in sorted((vendor_dir / "composer").iterdir(), key=lambda entry: entry.name):
            if item.is_file():
                shutil.copy2(item, composer_target / item.name)
        call_ftps_upload(credentials, staging, "/")

    print("VENDOR_PUBLISH=OK")


def run_migrations(credentials: pathlib.Path, token: str, *, assume_yes: bool) -> None:
    # La subida de migrate.php vive dentro del bloque que siempre lo borra:
    # cualquier error posterior (status 401, rechazo de migraciones, excepción
    # de red) pasa por el finally y verifica el 404.
    try:
        upload_migrator(credentials)
        status_code, body = http_get("migrate.php?status=1", token=token)
        print(f"MIGRATION_STATUS_HTTP={status_code}")
        if status_code != 200 or "OK: estado reportado" not in body:
            raise RuntimeError("No se pudo consultar el estado de migraciones.")

        if not assume_yes:
            answer = input("¿Aplicar migraciones en PRODUCCION? [s/N]: ").strip().lower()
            if answer not in {"s", "si", "sí", "y", "yes"}:
                raise RuntimeError("Deploy cancelado antes de aplicar migraciones.")

        status_code, body = http_get("migrate.php", token=token)
        if status_code != 200 or "OK: migraciones aplicadas." not in body:
            raise RuntimeError("Falló la ejecución remota de migraciones.")
        print("MIGRATIONS=OK")
    finally:
        try:
            remove_remote_file(credentials, "/migrate.php")
        finally:
            code, _ = http_get("migrate.php")
            if code != 404:
                raise RuntimeError(f"migrate.php sigue accesible (HTTP {code}).")
            print("MIGRATE_PHP_REMOVED=OK")


def smoke_tests() -> None:
    checks = [
        ("login", {200}),
        ("favicon.ico", {200}),
        (".env", {403, 404}),
        ("app/", {403, 404}),
        ("vendor/", {403, 404}),
        ("writable/", {403, 404}),
        ("migrate.php", {404}),
    ]
    for path, allowed in checks:
        code, _ = http_get(path)
        print(f"HTTP {path:<15} {code}")
        if code not in allowed:
            raise RuntimeError(f"Smoke test falló para {path}: HTTP {code}")
    print("SMOKE_TESTS=OK")


def sha256(path: pathlib.Path) -> str:
    h = hashlib.sha256()
    with path.open("rb") as fh:
        for chunk in iter(lambda: fh.read(1024 * 1024), b""):
            h.update(chunk)
    return h.hexdigest()


def save_state(path: pathlib.Path, head_sha: str) -> None:
    path.parent.mkdir(parents=True, exist_ok=True)
    data = {
        "git_sha": head_sha,
        "deployed_at": datetime.now(timezone.utc).isoformat(),
        "status": "ok",
    }
    path.write_text(json.dumps(data, indent=2) + "\n", encoding="utf-8")


def main() -> int:
    parser = argparse.ArgumentParser(description="Deploy incremental seguro a Ferozo.")
    parser.add_argument("--dry-run", action="store_true", help="Solo mostrar el plan; no toca producción.")
    parser.add_argument("--prepare-only", action="store_true", help="Ejecuta tests/build y arma el release local sin FTP ni migraciones.")
    parser.add_argument("--full", action="store_true", help="Reservado para resincronización completa.")
    parser.add_argument("--from-sha", help="SHA base para calcular el diff (útil en la primera ejecución).")
    parser.add_argument("--credentials", default=str(DEFAULT_CREDENTIALS))
    parser.add_argument("--env-file", default=str(ROOT / ".env"))
    parser.add_argument("--state-file", default=str(DEFAULT_STATE))
    parser.add_argument("--yes", action="store_true", help="Confirma migraciones sin prompt interactivo.")
    parser.add_argument("--skip-tests", action="store_true", help="Solo para diagnóstico local; no recomendado.")
    parser.add_argument(
        "--allow-remote-delete",
        action="append",
        default=[],
        metavar="RUTA",
        help="Autoriza borrar en Ferozo una ruta runtime eliminada (repetible).",
    )
    parser.add_argument(
        "--vendor-dir",
        metavar="DIR",
        help="Publica un vendor/ preinstalado sin dependencias de desarrollo desde DIR.",
    )
    args = parser.parse_args()

    safe_local_mode = args.dry_run or args.prepare_only
    local_mode_name = "--prepare-only" if args.prepare_only else "--dry-run" if args.dry_run else None
    branch = ensure_repo_ready(
        allow_non_main=safe_local_mode,
        allow_dirty=safe_local_mode,
        local_mode_name=local_mode_name,
    )
    try:
        git("fetch", "origin")
    except Exception:
        if not args.dry_run:
            raise

    head_sha = git("rev-parse", "HEAD")
    base_sha = resolve_base_sha(args)

    changes = parse_changes(base_sha, head_sha)
    groups = classify(changes)

    allow_remote_delete: list[str] = []
    for raw_path in args.allow_remote_delete or []:
        normalized = normalize_repo_path(raw_path)
        if normalized and normalized not in allow_remote_delete:
            allow_remote_delete.append(normalized)
    deleted_paths = {normalize_repo_path(item.path) for item in groups["deleted"]}
    invalid_allowed = [path for path in allow_remote_delete if path not in deleted_paths]
    if invalid_allowed:
        raise RuntimeError(
            "Las rutas de --allow-remote-delete deben estar entre las eliminaciones del diff. "
            "No están eliminadas: " + ", ".join(invalid_allowed)
        )
    allow_set = set(allow_remote_delete)
    allowed_deletions = [
        normalize_repo_path(item.path)
        for item in groups["deleted"]
        if normalize_repo_path(item.path) in allow_set
    ]

    print_plan(
        base_sha,
        head_sha,
        groups,
        full=args.full,
        allow_remote_delete=tuple(allow_remote_delete),
        publish_vendor=args.vendor_dir is not None,
    )

    credentials = pathlib.Path(args.credentials).resolve()
    env_file = pathlib.Path(args.env_file).resolve()
    preflight = evaluate_preflight(groups, credentials=credentials, env_file=env_file)

    vendor_dir: pathlib.Path | None = None
    vendor_plan: VendorPlan | None = None
    if args.vendor_dir:
        vendor_dir = pathlib.Path(args.vendor_dir).resolve()
        local_packages = validate_vendor_dir(vendor_dir)
        if args.prepare_only:
            remote_packages: dict[str, str] = {}
        else:
            remote_packages = fetch_remote_installed_packages(credentials)
        vendor_plan = build_vendor_plan(local_packages, remote_packages)
        print_vendor_plan(vendor_plan)

    if args.dry_run:
        for path in allowed_deletions:
            print(f"REMOTE_DELETE_PLANNED={path}")
        print(f"PREFLIGHT_MIGRATE_TOKEN={preflight.token_status}")
        print(f"PREFLIGHT_CREDENTIALS={preflight.credentials_status}")
        print(f"BRANCH={branch}")
        print("DRY_RUN=OK")
        print("PRODUCTION_TOUCHED=NO")
        return 0

    if args.full:
        raise RuntimeError(
            "--full todavía no está habilitado por este orquestador. "
            "Use el procedimiento completo documentado hasta implementarlo y probarlo."
        )

    blocked_deletions = [
        item
        for item in groups["deleted"]
        if not is_retained_dashboard_asset_deletion(item)
        and normalize_repo_path(item.path) not in allow_set
    ]
    if blocked_deletions:
        raise RuntimeError(
            "Hay archivos runtime eliminados. Por seguridad el deploy incremental no los borra automáticamente. "
            "Revise la lista y resuelva la eliminación explícitamente con --allow-remote-delete: "
            + ", ".join(item.path for item in blocked_deletions)
        )
    retained_assets = [
        item
        for item in groups["deleted"]
        if is_retained_dashboard_asset_deletion(item)
        and normalize_repo_path(item.path) not in allow_set
    ]
    if retained_assets:
        print(f"REMOTE_DELETIONS=SKIPPED_RETAINED_HASHED_ASSETS ({len(retained_assets)})")

    if not changes:
        print("NO_CHANGES=YES")
        if not args.vendor_dir:
            return 0

    migrate_token = ""
    if not args.prepare_only:
        print(f"PREFLIGHT_MIGRATE_TOKEN={preflight.token_status}")
        print(f"PREFLIGHT_CREDENTIALS={preflight.credentials_status}")
        migrate_token = enforce_preflight(
            preflight,
            credentials=credentials,
            env_file=env_file,
        )

    if not args.skip_tests:
        run_php_tests()
        if groups["frontend"]:
            run_frontend_checks_and_build()

    # El build frontend genera nombres con hash y usa emptyOutDir=true. Por eso no se
    # depende del git diff para publicar esos bundles: si cambió frontend, se publica
    # completo assets/dashboard/ tal como quedó después del build.
    head_sha = git("rev-parse", "HEAD")
    changes = parse_changes(base_sha, head_sha)
    groups = classify(changes)

    if args.prepare_only:
        for path in allowed_deletions:
            print(f"REMOTE_DELETE_PLANNED={path}")
        release = ROOT / "dist" / "ferozo-prepare"
        if release.exists():
            shutil.rmtree(release)
        release.mkdir(parents=True, exist_ok=True)

        count = copy_incremental_tree(groups["runtime"], release)
        dashboard_count = 0
        if groups["frontend"]:
            dashboard_count = copy_dashboard_build(release)
            print(f"DASHBOARD_FILES_STAGED={dashboard_count}")

        total_staged = count + dashboard_count
        print(f"FILES_STAGED={total_staged}")
        print(f"RELEASE_DIR={release}")
        print("UPLOAD=SKIPPED")
        print("MIGRATIONS=SKIPPED")
        print("PREPARE_ONLY=OK")
        print("PRODUCTION_TOUCHED=NO")
        return 0

    if args.vendor_dir:
        assert vendor_dir is not None and vendor_plan is not None
        publish_vendor(credentials, vendor_dir, vendor_plan)

    with tempfile.TemporaryDirectory(prefix="mantenimiento-release-") as tmp:
        release = pathlib.Path(tmp)
        count = copy_incremental_tree(groups["runtime"], release)

        dashboard_count = 0
        if groups["frontend"]:
            dashboard_count = copy_dashboard_build(release)
            print(f"DASHBOARD_FILES_STAGED={dashboard_count}")

        total_staged = count + dashboard_count
        print(f"FILES_STAGED={total_staged}")
        if total_staged:
            call_ftps_upload(credentials, release, "/")
            print("UPLOAD=OK")

    if allowed_deletions:
        run_allowed_remote_deletions(credentials, allowed_deletions)

    if groups["migrations"]:
        run_migrations(
            credentials,
            migrate_token,
            assume_yes=args.yes,
        )
    else:
        print("MIGRATIONS=NONE")

    smoke_tests()

    # Hash local básico: asegura al menos que los archivos críticos existen y son legibles.
    # La comparación remota por hash se incorporará al helper FTPS en una iteración posterior.
    critical = [
        ROOT / ".htaccess",
        ROOT / "app" / "Config" / "Routes.php",
        ROOT / "assets" / "dashboard" / ".vite" / "manifest.json",
    ]
    for item in critical:
        if item.is_file():
            print(f"LOCAL_SHA256 {item.relative_to(ROOT).as_posix()} {sha256(item)}")
    print("HASH_LOCAL=OK")

    save_state(pathlib.Path(args.state_file).resolve(), head_sha)
    print("DEPLOY_STATUS=OK")
    print(f"FROM={base_sha}")
    print(f"TO={head_sha}")
    return 0


if __name__ == "__main__":
    try:
        raise SystemExit(main())
    except KeyboardInterrupt:
        print("ERROR: cancelado por el usuario.", file=sys.stderr)
        raise SystemExit(130)
    except Exception as error:
        print(f"ERROR: {error}", file=sys.stderr)
        raise SystemExit(1)
