#!/usr/bin/env python3
"""Pruebas del control previo de scripts/deploy-ferozo.py.

Se ejecutan sin red, sin FTPS y sin tocar producción: todas las funciones
remotas se reemplazan con mocks.

    python -m unittest scripts/test_deploy_ferozo.py -v
"""

from __future__ import annotations

import contextlib
import importlib.util
import io
import pathlib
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

    def run_deploy(self, argv: list[str], *, diff_output: str = "") -> tuple[int | None, Exception | None, str, dict]:
        """Ejecuta main() con toda la capa remota y git reemplazados."""
        output = io.StringIO()
        with contextlib.ExitStack() as stack:
            mocks = {
                name: stack.enter_context(mock.patch.object(deploy, name))
                for name in REMOTE_FUNCTIONS
            }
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
