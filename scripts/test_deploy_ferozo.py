#!/usr/bin/env python3
"""Pruebas del control previo de scripts/deploy-ferozo.py.

Se ejecutan sin red, sin FTPS y sin tocar producción: todas las funciones
remotas se reemplazan con mocks.

    python -m unittest scripts/test_deploy_ferozo.py -v
"""

from __future__ import annotations

import contextlib
import ftplib
import importlib.util
import io
import json
import pathlib
import re
import sys
import tempfile
import unittest
from unittest import mock

MODULE_NAME = "deploy_ferozo"
MODULE_PATH = pathlib.Path(__file__).resolve().parents[1] / "scripts" / "deploy-ferozo.py"

REMOTE_FUNCTIONS = (
    "call_ftps_upload",
    "upload_migrator",
    "http_get",
    "remove_remote_file",
    "run_migrations",
    "run_php_tests",
    "run_frontend_checks_and_build",
    "smoke_tests",
)

MIGRATION_DIFF = "A\tapp/Database/Migrations/2026-12-09_000000_demo.php"
RUNTIME_DIFF = "A\tapp/Config/Routes.php"


def load_deploy_module():
    # El nombre del archivo tiene guiones: hay que registrarlo en sys.modules
    # antes de exec_module porque el módulo usa @dataclass.
    spec = importlib.util.spec_from_file_location(MODULE_NAME, MODULE_PATH)
    module = importlib.util.module_from_spec(spec)
    sys.modules[MODULE_NAME] = module
    spec.loader.exec_module(module)
    return module


deploy = load_deploy_module()


class DeployPreflightTests(unittest.TestCase):
    def setUp(self) -> None:
        self.tmp = tempfile.TemporaryDirectory()
        self.addCleanup(self.tmp.cleanup)
        self.workdir = pathlib.Path(self.tmp.name)
        self.credentials = self.workdir / ".ferozo-credentials"
        self.credentials.write_text("[ftp]\nhost = ftp.example.test\n", encoding="utf-8")
        self.env_file = self.workdir / ".env"
        self.state_file = self.workdir / "production.json"
        self.token = "token-de-prueba-0123456789abcdef0123456789abcdef"

    def write_env(self, content: str) -> pathlib.Path:
        self.env_file.write_text(content, encoding="utf-8")
        return self.env_file

    @staticmethod
    def fake_git(*args: str, diff_output: str = "") -> str:
        if args[:2] == ("branch", "--show-current"):
            return "main"
        if args[:1] == ("status",):
            return ""
        if args[:1] == ("rev-parse",):
            return "0" * 40
        if args[:2] == ("diff", "--name-status"):
            return diff_output
        return ""

    def run_deploy(
        self,
        argv: list[str],
        *,
        diff_output: str = "",
        extra_patches: dict | None = None,
        mock_attrs: dict | None = None,
    ) -> tuple[int | None, Exception | None, str, dict]:
        """Ejecuta main() con toda la capa remota y git reemplazados."""
        output = io.StringIO()
        with contextlib.ExitStack() as stack:
            mocks = {
                name: stack.enter_context(mock.patch.object(deploy, name))
                for name in REMOTE_FUNCTIONS
            }
            for name, attrs in (mock_attrs or {}).items():
                for key, value in attrs.items():
                    setattr(mocks[name], key, value)
            for name, value in (extra_patches or {}).items():
                stack.enter_context(mock.patch.object(deploy, name, value))
            mocks["git"] = stack.enter_context(
                mock.patch.object(
                    deploy,
                    "git",
                    side_effect=lambda *args: self.fake_git(*args, diff_output=diff_output),
                )
            )
            stack.enter_context(contextlib.redirect_stdout(output))
            stack.enter_context(contextlib.redirect_stderr(output))
            stack.enter_context(
                mock.patch.object(sys, "argv", ["deploy-ferozo.py", *argv])
            )
            code: int | None = None
            error: Exception | None = None
            try:
                code = deploy.main()
            except SystemExit as exc:  # por si algún camino usa sys.exit
                code = exc.code if isinstance(exc.code, int) else 1
            except Exception as exc:  # noqa: BLE001 - se inspecciona en cada prueba
                error = exc

        return code, error, output.getvalue(), mocks

    def base_args(self, *extra: str) -> list[str]:
        return [
            "--from-sha",
            "HEAD",
            "--credentials",
            str(self.credentials),
            "--env-file",
            str(self.env_file),
            "--state-file",
            str(self.state_file),
            *extra,
        ]

    def assert_no_remote_work(self, mocks: dict) -> None:
        for name in REMOTE_FUNCTIONS:
            self.assertEqual(mocks[name].call_count, 0, f"{name} no debería ejecutarse")

    def test_real_deploy_with_migrations_and_missing_token_aborts_before_any_work(self) -> None:
        # El .env no existe en la ruta indicada.
        code, error, output, mocks = self.run_deploy(
            self.base_args(), diff_output=MIGRATION_DIFF
        )

        self.assertIsNone(code)
        self.assertIsInstance(error, RuntimeError)
        self.assertIn("PRODUCTION_TOUCHED=NO", output)
        self.assertIn("PREFLIGHT_MIGRATE_TOKEN=FALTA", output)
        self.assertIn("MIGRATE_TOKEN", str(error))
        self.assertIn(str(self.env_file), str(error))
        self.assertIn("--env-file", str(error))
        self.assert_no_remote_work(mocks)

    def test_real_deploy_without_credentials_file_aborts_before_any_work(self) -> None:
        self.credentials.unlink()
        self.write_env(f"MIGRATE_TOKEN={self.token}\n")

        code, error, output, mocks = self.run_deploy(
            self.base_args(), diff_output=MIGRATION_DIFF
        )

        self.assertIsNone(code)
        self.assertIsInstance(error, RuntimeError)
        self.assertIn("PRODUCTION_TOUCHED=NO", output)
        self.assertIn("PREFLIGHT_CREDENTIALS=FALTA", output)
        self.assertIn("credenciales", str(error))
        self.assert_no_remote_work(mocks)

    def test_dry_run_with_migrations_and_missing_token_reports_falta_and_succeeds(self) -> None:
        code, error, output, mocks = self.run_deploy(
            self.base_args("--dry-run"), diff_output=MIGRATION_DIFF
        )

        self.assertIsNone(error)
        self.assertEqual(code, 0)
        self.assertIn("PREFLIGHT_MIGRATE_TOKEN=FALTA", output)
        self.assertIn("PREFLIGHT_CREDENTIALS=OK", output)
        self.assertIn("PRODUCTION_TOUCHED=NO", output)
        self.assert_no_remote_work(mocks)

    def test_dry_run_without_migrations_reports_no_requerido(self) -> None:
        code, error, output, _ = self.run_deploy(
            self.base_args("--dry-run"), diff_output=RUNTIME_DIFF
        )

        self.assertIsNone(error)
        self.assertEqual(code, 0)
        self.assertIn("PREFLIGHT_MIGRATE_TOKEN=NO_REQUERIDO", output)

    def test_real_deploy_rejects_short_token_in_preflight(self) -> None:
        self.write_env("MIGRATE_TOKEN=corto\n")

        code, error, output, mocks = self.run_deploy(
            self.base_args(), diff_output=MIGRATION_DIFF
        )

        self.assertIsNone(code)
        self.assertIsInstance(error, RuntimeError)
        self.assertIn("PREFLIGHT_MIGRATE_TOKEN=FALTA", output)
        self.assertIn("32", str(error))
        self.assertIn(str(self.env_file), str(error))
        self.assert_no_remote_work(mocks)

    def test_dry_run_never_prints_the_token(self) -> None:
        self.write_env(f"MIGRATE_TOKEN={self.token}\n")

        code, error, output, _ = self.run_deploy(
            self.base_args("--dry-run"), diff_output=MIGRATION_DIFF
        )

        self.assertIsNone(error)
        self.assertEqual(code, 0)
        self.assertIn("PREFLIGHT_MIGRATE_TOKEN=OK", output)
        self.assertNotIn(self.token, output)

    def test_real_deploy_passes_validated_token_to_run_migrations(self) -> None:
        self.write_env(f"MIGRATE_TOKEN={self.token}\n")

        code, error, output, mocks = self.run_deploy(
            self.base_args("--skip-tests"), diff_output=MIGRATION_DIFF
        )

        self.assertIsNone(error)
        self.assertEqual(code, 0)
        self.assertIn("PREFLIGHT_MIGRATE_TOKEN=OK", output)
        mocks["run_migrations"].assert_called_once_with(
            self.credentials, self.token, assume_yes=False
        )
        self.assertNotIn(self.token, output)

    def test_run_migrations_removes_migrator_when_status_returns_401(self) -> None:
        output = io.StringIO()
        with contextlib.ExitStack() as stack:
            stack.enter_context(contextlib.redirect_stdout(output))
            stack.enter_context(contextlib.redirect_stderr(output))
            upload = stack.enter_context(mock.patch.object(deploy, "upload_migrator"))
            get = stack.enter_context(mock.patch.object(deploy, "http_get"))
            remove = stack.enter_context(mock.patch.object(deploy, "remove_remote_file"))
            get.side_effect = [(401, "no autorizado"), (404, "no encontrado")]

            with self.assertRaises(RuntimeError) as caught:
                deploy.run_migrations(self.credentials, self.token, assume_yes=True)

        upload.assert_called_once_with(self.credentials)
        remove.assert_called_once_with(self.credentials, "/migrate.php")
        get.assert_any_call("migrate.php")
        self.assertIn("MIGRATE_PHP_REMOVED=OK", output.getvalue())
        self.assertNotIn(self.token, output.getvalue())
        self.assertNotIn(self.token, str(caught.exception))

    def test_run_migrations_fails_if_migrator_stays_reachable(self) -> None:
        output = io.StringIO()
        with contextlib.ExitStack() as stack:
            stack.enter_context(contextlib.redirect_stdout(output))
            stack.enter_context(contextlib.redirect_stderr(output))
            stack.enter_context(mock.patch.object(deploy, "upload_migrator"))
            get = stack.enter_context(mock.patch.object(deploy, "http_get"))
            remove = stack.enter_context(mock.patch.object(deploy, "remove_remote_file"))
            get.side_effect = [(401, "no autorizado"), (200, "todavía visible")]

            with self.assertRaises(RuntimeError) as caught:
                deploy.run_migrations(self.credentials, self.token, assume_yes=True)

        remove.assert_called_once_with(self.credentials, "/migrate.php")
        self.assertIn("sigue accesible", str(caught.exception))

    # --- Eliminaciones remotas explícitas ---------------------------------

    def test_allow_remote_delete_named_route_downloads_backup_then_deletes(self) -> None:
        diff = "D\tapp/Old/Thing.php"
        events: list[str] = []

        def fake_download(credentials, remote_path, local_path):
            events.append(f"download:{remote_path}")
            local_path = pathlib.Path(local_path)
            local_path.parent.mkdir(parents=True, exist_ok=True)
            local_path.write_text("contenido remoto", encoding="utf-8")
            return True

        download = mock.Mock(side_effect=fake_download)
        code, error, output, mocks = self.run_deploy(
            self.base_args("--skip-tests", "--allow-remote-delete", r"app\Old\Thing.php"),
            diff_output=diff,
            extra_patches={"ROOT": self.workdir, "download_remote_file": download},
            mock_attrs={"remove_remote_file": {"side_effect": lambda *a, **k: events.append("delete")}},
        )

        self.assertIsNone(error)
        self.assertEqual(code, 0)
        self.assertIn("REMOTE_DELETE=app/Old/Thing.php", output)
        self.assertNotIn("REMOTE_DELETE_ABSENT", output)
        download.assert_called_once()
        args = download.call_args.args
        self.assertEqual(args[0], self.credentials)
        self.assertEqual(args[1], "app/Old/Thing.php")
        backup_path = pathlib.Path(args[2])
        self.assertRegex(
            backup_path.as_posix(),
            r"\.deploy/backup-\d{8}-\d{6}/app/Old/Thing\.php$",
        )
        self.assertEqual(backup_path.read_text(encoding="utf-8"), "contenido remoto")
        self.assertEqual(events, ["download:app/Old/Thing.php", "delete"])
        mocks["remove_remote_file"].assert_called_once_with(
            self.credentials, "app/Old/Thing.php"
        )

    def test_allow_remote_delete_absent_prints_absent_and_continues(self) -> None:
        diff = "D\tapp/Old/Missing.php"
        download = mock.Mock(return_value=False)
        code, error, output, mocks = self.run_deploy(
            self.base_args("--skip-tests", "--allow-remote-delete", "app/Old/Missing.php"),
            diff_output=diff,
            extra_patches={"ROOT": self.workdir, "download_remote_file": download},
        )

        self.assertIsNone(error)
        self.assertEqual(code, 0)
        self.assertIn("REMOTE_DELETE_ABSENT=app/Old/Missing.php", output)
        self.assertNotIn("REMOTE_DELETE=app/Old/Missing.php", output)
        mocks["remove_remote_file"].assert_not_called()
        self.assertIn("DEPLOY_STATUS=OK", output)

    def test_allow_remote_delete_550_on_download_is_treated_as_absent(self) -> None:
        diff = "D\tapp/Old/Gone.php"
        download = mock.Mock(side_effect=ftplib.error_perm("550 No such file"))
        code, error, output, mocks = self.run_deploy(
            self.base_args("--skip-tests", "--allow-remote-delete", "app/Old/Gone.php"),
            diff_output=diff,
            extra_patches={"ROOT": self.workdir, "download_remote_file": download},
        )

        self.assertIsNone(error)
        self.assertEqual(code, 0)
        self.assertIn("REMOTE_DELETE_ABSENT=app/Old/Gone.php", output)
        mocks["remove_remote_file"].assert_not_called()

    def test_allow_remote_delete_path_not_in_diff_fails_before_touching_production(self) -> None:
        code, error, output, mocks = self.run_deploy(
            self.base_args("--skip-tests", "--allow-remote-delete", "app/No/Existe.php"),
            diff_output=RUNTIME_DIFF,
        )

        self.assertIsNone(code)
        self.assertIsInstance(error, RuntimeError)
        self.assertIn("app/No/Existe.php", str(error))
        self.assertIn("eliminaciones", str(error))
        self.assert_no_remote_work(mocks)

    def test_unnamed_runtime_deletion_still_blocks_real_deploy(self) -> None:
        code, error, _, mocks = self.run_deploy(
            self.base_args("--skip-tests"),
            diff_output="D\tapp/Old/Thing.php",
        )

        self.assertIsNone(code)
        self.assertIsInstance(error, RuntimeError)
        self.assertIn("app/Old/Thing.php", str(error))
        self.assertIn("--allow-remote-delete", str(error))
        self.assert_no_remote_work(mocks)

    def test_allow_remote_delete_unblocks_named_but_still_blocks_another(self) -> None:
        diff = "D\tapp/Old/Allowed.php\nD\tapp/Old/Blocked.php"
        code, error, _, mocks = self.run_deploy(
            self.base_args("--skip-tests", "--allow-remote-delete", "app/Old/Allowed.php"),
            diff_output=diff,
        )

        self.assertIsNone(code)
        self.assertIsInstance(error, RuntimeError)
        self.assertIn("app/Old/Blocked.php", str(error))
        self.assertNotIn("app/Old/Allowed.php", str(error))
        self.assert_no_remote_work(mocks)

    def test_dry_run_with_allow_remote_delete_only_prints_planned(self) -> None:
        download = mock.Mock()
        code, error, output, mocks = self.run_deploy(
            self.base_args("--dry-run", "--allow-remote-delete", "app/Old/Thing.php"),
            diff_output="D\tapp/Old/Thing.php",
            extra_patches={"ROOT": self.workdir, "download_remote_file": download},
        )

        self.assertIsNone(error)
        self.assertEqual(code, 0)
        self.assertIn("REMOTE_DELETE_PLANNED=app/Old/Thing.php", output)
        self.assertIn("DRY_RUN=OK", output)
        self.assertIn("PRODUCTION_TOUCHED=NO", output)
        download.assert_not_called()
        self.assert_no_remote_work(mocks)

    def test_prepare_only_with_allow_remote_delete_only_prints_planned(self) -> None:
        download = mock.Mock()
        code, error, output, mocks = self.run_deploy(
            self.base_args(
                "--prepare-only",
                "--skip-tests",
                "--allow-remote-delete",
                "app/Old/Thing.php",
            ),
            diff_output="D\tapp/Old/Thing.php",
            extra_patches={"ROOT": self.workdir, "download_remote_file": download},
        )

        self.assertIsNone(error)
        self.assertEqual(code, 0)
        self.assertIn("REMOTE_DELETE_PLANNED=app/Old/Thing.php", output)
        self.assertIn("PREPARE_ONLY=OK", output)
        self.assertIn("PRODUCTION_TOUCHED=NO", output)
        download.assert_not_called()
        self.assert_no_remote_work(mocks)

    def write_credentials_with_server_path(self) -> None:
        """Como las reales: traen la ruta del disco, que por FTP no es la app."""
        self.credentials.write_text(
            "[ftp]\nhost = ftp.example.test\nuser = u\npassword = p\n"
            "[paths]\nmantenimiento_dir = /home/u/example.test/public_html/mantenimiento\n",
            encoding="utf-8",
        )

    def test_remote_paths_start_at_the_same_root_as_the_upload(self) -> None:
        self.assertEqual(deploy.remote_app_path("app/Old/Thing.php"), "/app/Old/Thing.php")
        self.assertEqual(deploy.remote_app_path(r"app\Old\Thing.php"), "/app/Old/Thing.php")
        self.assertEqual(deploy.remote_app_path("/migrate.php"), "/migrate.php")
        self.assertEqual(deploy.remote_app_path("/"), "/")
        with self.assertRaisesRegex(RuntimeError, "Ruta remota inválida"):
            deploy.remote_app_path("app/../.env")

    def test_migrator_is_deleted_where_it_was_uploaded(self) -> None:
        self.write_credentials_with_server_path()
        fake_client = mock.Mock()
        with mock.patch.object(deploy.ftplib, "FTP_TLS", return_value=fake_client), \
                mock.patch.object(deploy, "call_ftps_upload") as upload:
            deploy.upload_migrator(self.credentials)
            deploy.remove_remote_file(self.credentials, "/migrate.php")

        self.assertEqual(upload.call_args.args[2], "/")
        fake_client.delete.assert_called_once_with("/migrate.php")

    def test_backup_is_downloaded_from_the_published_app(self) -> None:
        self.write_credentials_with_server_path()
        fake_client = mock.Mock()
        target = self.credentials.parent / "backup" / "Thing.php"
        with mock.patch.object(deploy.ftplib, "FTP_TLS", return_value=fake_client):
            self.assertTrue(
                deploy.download_remote_file(self.credentials, "app/Old/Thing.php", target)
            )

        self.assertEqual(fake_client.retrbinary.call_args.args[0], "RETR /app/Old/Thing.php")

    # --- Publicación de vendor preparado ---------------------------------

    def write_lock(self, packages: dict[str, str]) -> None:
        lock = {
            "packages": [
                {"name": name, "version": version}
                for name, version in packages.items()
            ]
        }
        (self.workdir / "composer.lock").write_text(
            json.dumps(lock, indent=2), encoding="utf-8"
        )

    def create_prepared_vendor(
        self,
        packages: dict[str, str],
        *,
        dev: bool = False,
        include_autoload: bool = True,
        skip_dirs: tuple[str, ...] = (),
    ) -> pathlib.Path:
        vendor = self.workdir / "prepared-vendor"
        composer = vendor / "composer"
        composer.mkdir(parents=True, exist_ok=True)
        if include_autoload:
            (vendor / "autoload.php").write_text("<?php\n", encoding="utf-8")
        installed = {
            "packages": [
                {"name": name, "version": version}
                for name, version in packages.items()
            ],
            "dev": dev,
            "dev-package-names": ["vendor/dev"] if dev else [],
        }
        (composer / "installed.json").write_text(
            json.dumps(installed, indent=2), encoding="utf-8"
        )
        for name in packages:
            if name in skip_dirs:
                continue
            package_dir = vendor / name
            package_dir.mkdir(parents=True, exist_ok=True)
            (package_dir / "composer.json").write_text(
                json.dumps({"name": name}), encoding="utf-8"
            )
        return vendor

    def test_validate_vendor_dir_accepts_matching_prepared_vendor(self) -> None:
        packages = {
            "vendor/a": "v1.0.0",
            "vendor/b": "2.0.0",
            "composer/pcre": "3.3.2",
        }
        self.write_lock(packages)
        vendor = self.create_prepared_vendor(packages)

        with mock.patch.object(deploy, "ROOT", self.workdir):
            result = deploy.validate_vendor_dir(vendor)

        self.assertEqual(result, packages)

    def test_vendor_dir_rejects_dev_true(self) -> None:
        packages = {"vendor/a": "1.0.0"}
        self.write_lock(packages)
        vendor = self.create_prepared_vendor(packages, dev=True)

        with mock.patch.object(deploy, "ROOT", self.workdir):
            with self.assertRaises(RuntimeError) as caught:
                deploy.validate_vendor_dir(vendor)

        self.assertIn("dev", str(caught.exception))

    def test_vendor_dir_rejects_missing_autoload(self) -> None:
        packages = {"vendor/a": "1.0.0"}
        self.write_lock(packages)
        vendor = self.create_prepared_vendor(packages, include_autoload=False)

        with mock.patch.object(deploy, "ROOT", self.workdir):
            with self.assertRaises(RuntimeError) as caught:
                deploy.validate_vendor_dir(vendor)

        self.assertIn("autoload.php", str(caught.exception))

    def test_vendor_dir_rejects_version_mismatch_and_names_it(self) -> None:
        packages = {"vendor/a": "1.0.0", "vendor/b": "2.0.0"}
        self.write_lock(packages)
        vendor = self.create_prepared_vendor({"vendor/a": "1.1.0", "vendor/b": "2.0.0"})

        with mock.patch.object(deploy, "ROOT", self.workdir):
            with self.assertRaises(RuntimeError) as caught:
                deploy.validate_vendor_dir(vendor)

        message = str(caught.exception)
        self.assertIn("versiones distintas", message)
        self.assertIn("vendor/a", message)
        self.assertIn("1.0.0", message)
        self.assertIn("1.1.0", message)

    def test_vendor_dir_rejects_missing_and_extra_packages(self) -> None:
        self.write_lock({"vendor/a": "1.0.0", "vendor/missing": "2.0.0"})
        vendor = self.create_prepared_vendor({"vendor/a": "1.0.0", "vendor/extra": "3.0.0"})

        with mock.patch.object(deploy, "ROOT", self.workdir):
            with self.assertRaises(RuntimeError) as caught:
                deploy.validate_vendor_dir(vendor)

        message = str(caught.exception)
        self.assertIn("faltantes en el vendor", message)
        self.assertIn("vendor/missing", message)
        self.assertIn("sobrantes en el vendor", message)
        self.assertIn("vendor/extra", message)

    def test_vendor_dir_rejects_missing_package_folder(self) -> None:
        packages = {"vendor/a": "1.0.0", "composer/pcre": "3.3.2"}
        self.write_lock(packages)
        vendor = self.create_prepared_vendor(packages, skip_dirs=("composer/pcre",))

        with mock.patch.object(deploy, "ROOT", self.workdir):
            with self.assertRaises(RuntimeError) as caught:
                deploy.validate_vendor_dir(vendor)

        self.assertIn("composer/pcre", str(caught.exception))

    def test_invalid_vendor_dir_aborts_main_before_any_remote_work(self) -> None:
        packages = {"vendor/a": "1.0.0"}
        self.write_lock(packages)
        vendor = self.create_prepared_vendor(packages, dev=True)
        download = mock.Mock()
        code, error, _, mocks = self.run_deploy(
            self.base_args("--skip-tests", "--vendor-dir", str(vendor)),
            diff_output="",
            extra_patches={"ROOT": self.workdir, "download_remote_file": download},
        )

        self.assertIsNone(code)
        self.assertIsInstance(error, RuntimeError)
        self.assertIn("dev", str(error))
        download.assert_not_called()
        self.assert_no_remote_work(mocks)

    def test_build_vendor_plan_computes_upload_keep_and_remote_only(self) -> None:
        local = {
            "vendor/new": "1.0.0",
            "vendor/changed": "2.0.0",
            "vendor/same": "v3.1.1",
        }
        remote = {
            "vendor/changed": "1.5.0",
            "vendor/same": "v3.1.1",
            "vendor/old": "0.9.0",
        }

        plan = deploy.build_vendor_plan(local, remote)
        output = io.StringIO()
        with contextlib.redirect_stdout(output):
            deploy.print_vendor_plan(plan)

        rendered = output.getvalue()
        self.assertIn("VENDOR_UPLOAD=vendor/new NUEVO -> 1.0.0", rendered)
        self.assertIn("VENDOR_UPLOAD=vendor/changed 1.5.0 -> 2.0.0", rendered)
        self.assertNotIn("VENDOR_UPLOAD=vendor/same", rendered)
        self.assertIn("VENDOR_KEEP=1", rendered)
        self.assertIn("VENDOR_REMOTE_ONLY=vendor/old", rendered)
        self.assertEqual(plan.keeps, 1)

    def test_dry_run_with_vendor_dir_prints_plan_from_remote_installed_json(self) -> None:
        packages = {
            "vendor/same": "v3.1.1",
            "vendor/changed": "2.0.0",
            "vendor/new": "1.0.0",
        }
        self.write_lock(packages)
        vendor = self.create_prepared_vendor(packages)
        remote_installed = {
            "packages": [
                {"name": "vendor/same", "version": "v3.1.1"},
                {"name": "vendor/changed", "version": "1.0.0"},
                {"name": "vendor/old", "version": "0.5.0"},
            ],
            "dev": False,
            "dev-package-names": [],
        }

        def fake_download(credentials, remote_path, local_path):
            if remote_path == "vendor/composer/installed.json":
                pathlib.Path(local_path).write_text(
                    json.dumps(remote_installed), encoding="utf-8"
                )
                return True
            return False

        download = mock.Mock(side_effect=fake_download)
        code, error, output, mocks = self.run_deploy(
            self.base_args("--dry-run", "--vendor-dir", str(vendor)),
            diff_output="",
            extra_patches={"ROOT": self.workdir, "download_remote_file": download},
        )

        self.assertIsNone(error)
        self.assertEqual(code, 0)
        self.assertIn("VENDOR_UPLOAD=vendor/changed 1.0.0 -> 2.0.0", output)
        self.assertIn("VENDOR_UPLOAD=vendor/new NUEVO -> 1.0.0", output)
        self.assertIn("VENDOR_KEEP=1", output)
        self.assertIn("VENDOR_REMOTE_ONLY=vendor/old", output)
        self.assertIn("DRY_RUN=OK", output)
        self.assertIn("PRODUCTION_TOUCHED=NO", output)
        self.assert_no_remote_work(mocks)

    def test_remote_installed_missing_treats_all_packages_as_new(self) -> None:
        packages = {"vendor/a": "1.0.0", "vendor/b": "2.0.0"}
        self.write_lock(packages)
        vendor = self.create_prepared_vendor(packages)
        download = mock.Mock(return_value=False)
        code, error, output, _ = self.run_deploy(
            self.base_args("--dry-run", "--vendor-dir", str(vendor)),
            diff_output="",
            extra_patches={"ROOT": self.workdir, "download_remote_file": download},
        )

        self.assertIsNone(error)
        self.assertEqual(code, 0)
        self.assertIn("VENDOR_UPLOAD=vendor/a NUEVO -> 1.0.0", output)
        self.assertIn("VENDOR_UPLOAD=vendor/b NUEVO -> 2.0.0", output)
        self.assertIn("VENDOR_KEEP=0", output)

    def test_real_vendor_publish_backup_then_packages_then_metadata_before_release(self) -> None:
        local_packages = {
            "vendor/same": "v3.1.1",
            "vendor/changed": "2.0.0",
            "vendor/new": "1.0.0",
            "composer/pcre": "3.3.2",
        }
        self.write_lock(local_packages)
        vendor = self.create_prepared_vendor(local_packages)
        (self.workdir / "app" / "Config").mkdir(parents=True, exist_ok=True)
        (self.workdir / "app" / "Config" / "Routes.php").write_text(
            "<?php\n", encoding="utf-8"
        )
        remote_installed = {
            "packages": [
                {"name": "vendor/same", "version": "v3.1.1"},
                {"name": "vendor/changed", "version": "1.0.0"},
                {"name": "vendor/old", "version": "0.5.0"},
            ],
            "dev": False,
            "dev-package-names": [],
        }
        events: list[str] = []

        def fake_download(credentials, remote_path, local_path):
            events.append(f"download:{remote_path}")
            local_path = pathlib.Path(local_path)
            local_path.parent.mkdir(parents=True, exist_ok=True)
            if remote_path == "vendor/composer/installed.json":
                local_path.write_text(json.dumps(remote_installed), encoding="utf-8")
            else:
                local_path.write_bytes(b"backup")
            return True

        download = mock.Mock(side_effect=fake_download)
        list_files = mock.Mock(
            side_effect=lambda credentials, remote_dir: (
                events.append(f"list:{remote_dir}") or ["installed.json", "autoload_files.php"]
            )
        )

        def fake_upload(credentials, local_dir, remote="/"):
            local_path = pathlib.Path(local_dir)
            relative = sorted(
                item.relative_to(local_path).as_posix()
                for item in local_path.rglob("*")
                if item.is_file()
            )
            if (local_path / "vendor" / "autoload.php").is_file():
                phase = "upload-metadata"
            elif any(item.startswith("app/") for item in relative):
                phase = "upload-release"
            else:
                phase = "upload-packages"
            events.append(f"{phase}:{','.join(relative)}")

        smoke = []
        code, error, output, mocks = self.run_deploy(
            self.base_args("--skip-tests", "--vendor-dir", str(vendor)),
            diff_output=RUNTIME_DIFF,
            extra_patches={
                "ROOT": self.workdir,
                "download_remote_file": download,
                "list_remote_directory_files": list_files,
            },
            mock_attrs={
                "call_ftps_upload": {"side_effect": fake_upload},
                "smoke_tests": {"side_effect": lambda: smoke.append("smoke")},
            },
        )

        self.assertIsNone(error)
        self.assertEqual(code, 0)
        self.assertIn("VENDOR_BACKUP=", output)
        self.assertIn("VENDOR_PUBLISH=OK", output)
        self.assertIn("DEPLOY_STATUS=OK", output)
        self.assertIn("MIGRATIONS=NONE", output)
        self.assertEqual(smoke, ["smoke"])
        mocks["run_migrations"].assert_not_called()

        backup_index = next(
            index for index, item in enumerate(events) if item.startswith("download:vendor/autoload.php")
        )
        packages_index = next(
            index for index, item in enumerate(events) if item.startswith("upload-packages:")
        )
        metadata_index = next(
            index for index, item in enumerate(events) if item.startswith("upload-metadata:")
        )
        release_index = next(
            index for index, item in enumerate(events) if item.startswith("upload-release:")
        )
        self.assertLess(backup_index, packages_index)
        self.assertLess(packages_index, metadata_index)
        self.assertLess(metadata_index, release_index)
        self.assertIn("list:vendor/composer", events)
        self.assertLess(events.index("list:vendor/composer"), packages_index)
        metadata = events[metadata_index]
        self.assertIn("vendor/autoload.php", metadata)
        self.assertIn("vendor/composer/installed.json", metadata)
        self.assertNotIn("vendor/composer/pcre/", metadata)

        backup_dirs = list((self.workdir / ".deploy").glob("backup-vendor-*"))
        self.assertEqual(len(backup_dirs), 1)
        self.assertTrue((backup_dirs[0] / "vendor" / "autoload.php").is_file())
        self.assertTrue(
            (backup_dirs[0] / "vendor" / "composer" / "installed.json").is_file()
        )

    def test_vendor_dir_with_no_changes_publishes_and_finishes_ok(self) -> None:
        packages = {"vendor/a": "1.0.0"}
        self.write_lock(packages)
        vendor = self.create_prepared_vendor(packages)
        download = mock.Mock(return_value=False)
        code, error, output, mocks = self.run_deploy(
            self.base_args("--skip-tests", "--vendor-dir", str(vendor)),
            diff_output="",
            extra_patches={
                "ROOT": self.workdir,
                "download_remote_file": download,
                "list_remote_directory_files": mock.Mock(return_value=[]),
            },
        )

        self.assertIsNone(error)
        self.assertEqual(code, 0)
        self.assertIn("NO_CHANGES=YES", output)
        self.assertIn("VENDOR_PUBLISH=OK", output)
        self.assertIn("DEPLOY_STATUS=OK", output)
        self.assertIn("MIGRATIONS=NONE", output)
        mocks["smoke_tests"].assert_called_once()
        self.assertEqual(mocks["call_ftps_upload"].call_count, 2)

    def test_vendor_dir_suppresses_composer_lock_warning(self) -> None:
        packages = {"vendor/a": "1.0.0"}
        self.write_lock(packages)
        vendor = self.create_prepared_vendor(packages)
        (self.workdir / "composer.lock").read_text(encoding="utf-8")
        download = mock.Mock(return_value=False)
        code, error, output, _ = self.run_deploy(
            self.base_args("--dry-run", "--vendor-dir", str(vendor)),
            diff_output="M\tcomposer.lock",
            extra_patches={"ROOT": self.workdir, "download_remote_file": download},
        )

        self.assertIsNone(error)
        self.assertEqual(code, 0)
        self.assertNotIn("composer.lock cambió. vendor/ NO se publicará", output)

    def test_without_vendor_dir_composer_lock_warning_is_unchanged(self) -> None:
        code, error, output, _ = self.run_deploy(
            self.base_args("--dry-run"),
            diff_output="M\tcomposer.lock",
        )

        self.assertIsNone(error)
        self.assertEqual(code, 0)
        self.assertIn("composer.lock cambió. vendor/ NO se publicará", output)

    def test_list_remote_directory_files_ignores_subdirectories(self) -> None:
        self.write_credentials_with_server_path()
        fake_client = mock.Mock()
        fake_client.mlsd.return_value = [
            ("installed.json", {"type": "file"}),
            ("pcre", {"type": "dir"}),
            (".", {"type": "dir"}),
            ("InstalledVersions.php", {"type": "file"}),
        ]
        with mock.patch.object(deploy.ftplib, "FTP_TLS", return_value=fake_client):
            files = deploy.list_remote_directory_files(
                self.credentials, "vendor/composer"
            )

        self.assertEqual(files, ["InstalledVersions.php", "installed.json"])
        fake_client.mlsd.assert_called_once_with(
            "/vendor/composer", facts=["type"]
        )


class PhpUnitRunnerTests(unittest.TestCase):
    """Resolución del runner de PHPUnit: PHP de Windows, WSL o error explícito."""

    def test_phpunit_command_uses_committed_configuration(self) -> None:
        root = pathlib.PureWindowsPath(r"C:\repo")
        command = deploy.phpunit_command("php", root)

        self.assertEqual(command[0], "php")
        self.assertIn("-c", command)
        self.assertEqual(
            command[command.index("-c") + 1],
            str(root / "phpunit.dist.xml"),
        )
        self.assertIn("--no-coverage", command)

    def test_phpunit_command_enables_extensions_for_xampp(self) -> None:
        command = deploy.phpunit_command(
            r"C:\xampp\php\php.exe", pathlib.PureWindowsPath(r"C:\repo")
        )

        self.assertEqual(
            command[:5],
            [r"C:\xampp\php\php.exe", "-d", "extension=gd", "-d", "extension=zip"],
        )

    def test_wsl_posix_path_maps_windows_drive(self) -> None:
        self.assertEqual(
            deploy.wsl_posix_path(pathlib.PureWindowsPath(r"C:\Programacion\mantenimiento")),
            "/mnt/c/Programacion/mantenimiento",
        )

    def test_wsl_phpunit_command_quotes_path_with_spaces(self) -> None:
        command = deploy.wsl_phpunit_command(
            pathlib.PureWindowsPath(r"C:\Mi Carpeta\repo")
        )

        self.assertEqual(command[:3], ["wsl.exe", "bash", "-lc"])
        self.assertIn("'/mnt/c/Mi Carpeta/repo'", command[3])
        self.assertIn("-c phpunit.dist.xml", command[3])
        self.assertIn("--no-coverage", command[3])

    def test_run_php_tests_prefers_local_php(self) -> None:
        with contextlib.ExitStack() as stack:
            output = stack.enter_context(contextlib.redirect_stdout(io.StringIO()))
            stack.enter_context(mock.patch.object(deploy, "resolve_php", return_value="php"))
            run = stack.enter_context(
                mock.patch.object(deploy.subprocess, "run", return_value=mock.Mock(returncode=0))
            )
            deploy.run_php_tests()

        self.assertEqual(run.call_args.args[0][0], "php")
        self.assertEqual(run.call_args.kwargs["cwd"], str(deploy.ROOT))
        self.assertIn("PHPUNIT=RUNNING", output.getvalue())

    def test_run_php_tests_falls_back_to_wsl_without_windows_php(self) -> None:
        with contextlib.ExitStack() as stack:
            output = stack.enter_context(contextlib.redirect_stdout(io.StringIO()))
            stack.enter_context(mock.patch.object(deploy, "resolve_php", return_value=None))
            stack.enter_context(
                mock.patch.object(deploy, "ROOT", pathlib.PureWindowsPath(r"C:\repo"))
            )
            stack.enter_context(mock.patch.object(deploy.os, "name", "nt"))
            stack.enter_context(
                mock.patch.object(
                    deploy.shutil, "which", return_value=r"C:\Windows\System32\wsl.exe"
                )
            )
            run = stack.enter_context(
                mock.patch.object(deploy.subprocess, "run", return_value=mock.Mock(returncode=0))
            )
            deploy.run_php_tests()

        command = run.call_args.args[0]
        self.assertEqual(command[:3], ["wsl.exe", "bash", "-lc"])
        self.assertIsNone(run.call_args.kwargs["cwd"])
        self.assertIn("PHPUNIT=RUNNING_WSL", output.getvalue())

    def test_run_php_tests_fails_without_php_or_wsl(self) -> None:
        with contextlib.ExitStack() as stack:
            stack.enter_context(mock.patch.object(deploy, "resolve_php", return_value=None))
            stack.enter_context(mock.patch.object(deploy.os, "name", "posix"))
            stack.enter_context(
                mock.patch.object(deploy.shutil, "which", return_value=None)
            )
            run = stack.enter_context(mock.patch.object(deploy.subprocess, "run"))

            with self.assertRaises(RuntimeError) as caught:
                deploy.run_php_tests()

        run.assert_not_called()
        self.assertIn("WSL", str(caught.exception))


if __name__ == "__main__":
    unittest.main()
