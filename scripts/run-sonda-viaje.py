#!/usr/bin/env python3
"""Sonda de SOLO LECTURA de un viaje contra produccion Ferozo.

Sube `sonda-viaje-detalle.php` a la raiz del release por FTPS, lo ejecuta con el
header `X-Migrate-Token`, guarda el JSON en `tmp/` y borra el script del release.

El script no escribe en la base: todas sus consultas son SELECT.

Uso:
    python scripts/run-sonda-viaje.py --viaje 25
    python scripts/run-sonda-viaje.py --viaje 25 --modelo operativo
    python scripts/run-sonda-viaje.py --viaje 25 --empresa-id 4 --salida tmp/viaje25-prod.json
"""
from __future__ import annotations

import argparse
import importlib.util
import json
import pathlib
import sys
import urllib.error
import urllib.parse
import urllib.request

ROOT = pathlib.Path(__file__).resolve().parents[1]
SCRIPT_NAME = "sonda-viaje-detalle.php"
URL_BASE = "https://vogelconsultoria.com.ar/mantenimiento/" + SCRIPT_NAME
SALIDA_DIR = ROOT / "tmp"

spec = importlib.util.spec_from_file_location("ferozo_ftps", ROOT / "scripts" / "ferozo-ftps.py")
ferozo = importlib.util.module_from_spec(spec)
sys.modules["ferozo_ftps"] = ferozo
spec.loader.exec_module(ferozo)


def leer_token(ruta: pathlib.Path) -> str:
    for line in ruta.read_text(encoding="utf-8-sig").splitlines():
        if line.strip().startswith("MIGRATE_TOKEN"):
            return line.split("=", 1)[1].strip().strip("'\"")
    return ""


def main() -> int:
    parser = argparse.ArgumentParser()
    parser.add_argument("--viaje", required=True, help="Numero de viaje a inspeccionar.")
    parser.add_argument("--modelo", default="ambos", choices=["ambos", "operativo", "historico"])
    parser.add_argument("--empresa-id", default="")
    parser.add_argument("--salida", default="")
    parser.add_argument("--token-file", default=str(ROOT / ".env"))
    parser.add_argument("--credentials", default=str(ROOT / ".ferozo-credentials"))
    parser.add_argument("--keep", action="store_true", help="No borra el script del release al terminar.")
    args = parser.parse_args()

    token = leer_token(pathlib.Path(args.token_file))
    if not token:
        print("ERROR: no se encontro MIGRATE_TOKEN en " + args.token_file)
        return 1

    params: dict[str, str] = {"viaje": args.viaje, "modelo": args.modelo}
    if args.empresa_id:
        params["empresa_id"] = args.empresa_id
    url = URL_BASE + "?" + urllib.parse.urlencode(params)

    cliente = ferozo.connect(pathlib.Path(args.credentials))
    try:
        origen = ROOT / "scripts" / SCRIPT_NAME
        with origen.open("rb") as handle:
            cliente.storbinary(f"STOR /{SCRIPT_NAME}", handle, blocksize=256 * 1024)
        print("SCRIPT_SUBIDO " + SCRIPT_NAME)
        print("URL " + url)

        peticion = urllib.request.Request(url, headers={"X-Migrate-Token": token})
        try:
            with urllib.request.urlopen(peticion, timeout=300) as respuesta:
                codigo = respuesta.status
                crudo = respuesta.read()
        except urllib.error.HTTPError as error:
            codigo = error.code
            crudo = error.read()

        print(f"--- HTTP {codigo} ---")
        cuerpo = crudo.decode("utf-8", errors="replace")
        if codigo != 200:
            print(cuerpo)
            return 1

        SALIDA_DIR.mkdir(parents=True, exist_ok=True)
        destino = pathlib.Path(args.salida) if args.salida else SALIDA_DIR / f"sonda-viaje-{args.viaje}.json"
        destino.write_text(cuerpo, encoding="utf-8")
        print("INFORME " + str(destino))

        informe = json.loads(cuerpo)
        print("--- RESUMEN ---")
        print(json.dumps({
            "ambiente": informe.get("ambiente"),
            "base_datos": informe.get("base_datos"),
            "numero_buscado": informe.get("numero_buscado"),
            "resumen": informe.get("resumen"),
        }, ensure_ascii=False, indent=2))
    finally:
        if not args.keep:
            try:
                cliente.delete("/" + SCRIPT_NAME)
                print("BORRADO " + SCRIPT_NAME)
            except Exception as error:  # noqa: BLE001
                print(f"NO_SE_PUDO_BORRAR ({type(error).__name__}: {error})")
        try:
            cliente.quit()
        except Exception:  # noqa: BLE001
            cliente.close()
    return 0


if __name__ == "__main__":
    sys.exit(main())
