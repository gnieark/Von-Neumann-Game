import argparse
from pathlib import Path
import sys

from others_control.manager.errors import ManagerError
from others_control.manager.settings import MANAGER_CONFIG, load_settings
from others_control.api.settings import load_api_settings
from others_control.api.app import create_app


def main(argv=None):
    parser = argparse.ArgumentParser(description='Serveur HTTP local du gestionnaire Others.')
    parser.add_argument('--config', type=Path, default=MANAGER_CONFIG)
    parser.add_argument('--api-config', type=Path, default=Path('/etc/others-control/api.toml'))
    parser.add_argument('--export-openapi', action='store_true', help='Afficher le contrat JSON sans démarrer le service')
    args = parser.parse_args(argv)
    try:
        api_settings = load_api_settings(args.api_config)
        app = create_app(load_settings(args.config), api_settings)
        if args.export_openapi:
            import json
            print(json.dumps(app.openapi(), ensure_ascii=False, indent=2))
            return 0
        import uvicorn
        uvicorn.run(app, host='127.0.0.1', port=api_settings.port, proxy_headers=False,
                    access_log=False, server_header=False)
        return 0
    except (ManagerError, OSError, ValueError):
        print('Configuration HTTP invalide ou inaccessible.', file=sys.stderr)
        return 1
