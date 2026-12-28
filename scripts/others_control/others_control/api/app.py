import asyncio
from contextlib import asynccontextmanager, suppress
import json
import sqlite3
from urllib.request import urlopen

from fastapi import FastAPI, Path, Header, Query, Response
from fastapi.exceptions import RequestValidationError
from starlette.exceptions import HTTPException

from others_control.manager.errors import ManagerError
from others_control.manager.repository import Repository, TERMINAL
from others_control.manager.health import recent
from .authentication import Guard, error
from .settings import read_token
from .schemas import API_VERSION, DirectiveInput, Directive, DirectivePage, ErrorResponse, Live, Ready, present


def create_app(settings, api_settings, *, probe_game=True):
    async def monitor():
        def check():
            try:
                with urlopen(settings.base_url + '/api/version', timeout=3) as response:
                    body = json.loads(response.read(4096))
                    return response.status == 200 and type(body.get('apiVersion')) is int
            except Exception:
                return False
        while True:
            app.state.game = 'available' if await asyncio.to_thread(check) else 'unavailable'
            await asyncio.sleep(30)

    @asynccontextmanager
    async def lifespan(app):
        app.state.token = read_token(api_settings.token_file)
        task = asyncio.create_task(monitor()) if probe_game else None
        try:
            yield
        finally:
            if task:
                task.cancel()
                with suppress(asyncio.CancelledError):
                    await task
            app.state.token = None

    errors = {status: {'model': ErrorResponse} for status in (401,403,404,405,409,413,415,422,503,500)}
    app = FastAPI(title='Others fleet control', version=API_VERSION, lifespan=lifespan,
                  docs_url=None, redoc_url=None, openapi_url=None, responses=errors)
    app.state.game = 'unknown'
    app.add_middleware(Guard, state=app.state)

    @app.exception_handler(RequestValidationError)
    async def invalid(request, exc):
        return error(422, 'invalid_request')

    @app.exception_handler(HTTPException)
    async def http_error(request, exc):
        return error(exc.status_code, 'not_found' if exc.status_code == 404 else 'method_not_allowed')

    @app.exception_handler(ManagerError)
    async def manager_error(request, exc):
        invalid_codes = {'invalid_directive', 'invalid_api_key', 'invalid_fleet_id', 'unknown_strategy',
                         'invalid_target_frame', 'invalid_target', 'invalid_idempotency_key', 'invalid_pagination'}
        status = {'directive_not_found':404, 'idempotency_conflict':409, 'fleet_already_managed':409,
                  'queue_full':503}.get(exc.code, 422 if exc.code in invalid_codes else 503)
        return error(status, exc.code if status != 503 or exc.code == 'queue_full' else 'registry_unavailable')

    async def unavailable(request, exc):
        return error(503, 'registry_unavailable')
    app.add_exception_handler(sqlite3.Error, unavailable)
    app.add_exception_handler(OSError, unavailable)

    @app.post('/v1/directives', response_model=Directive, status_code=202,
              responses={200:{'model':Directive}}, operation_id='submitDirective')
    def submit(payload: DirectiveInput, response: Response,
               idempotency_key: str = Header(alias='Idempotency-Key', min_length=1, max_length=128)):
        repo = Repository(settings)
        row, created = repo.submit(payload.payload(), idempotency_key, emitter=api_settings.emitter)
        response.status_code = 202 if created else 200
        response.headers['Location'] = '/v1/directives/' + row['id']
        return present(repo.get(row['id']))

    @app.get('/v1/directives', response_model=DirectivePage, operation_id='listDirectives')
    def listing(fleetId: str | None = Query(default=None, pattern=r'^fleet_[A-Za-z0-9_-]{1,100}$'),
                limit: int = Query(default=100, ge=1, le=500), offset: int = Query(default=0, ge=0)):
        repo = Repository(settings)
        rows = repo.list(fleetId, limit=limit, offset=offset)
        return DirectivePage(directives=[present(repo.get(row['id'])) for row in rows],
                             nextOffset=offset+len(rows) if len(rows)==limit else None)

    @app.get('/v1/fleets/{fleetId}/directive', response_model=Directive, operation_id='getFleetDirective')
    def current(fleetId: str = Path(pattern=r'^fleet_[A-Za-z0-9_-]{1,100}$')):
        """Return the non-terminal assignment, including queued fleets. No assignment returns 404 fleet_not_managed."""
        row = Repository(settings).current(fleetId)
        if row is None:
            return error(404, 'fleet_not_managed')
        return present(row)

    @app.get('/v1/directives/{directiveId}', response_model=Directive, operation_id='getDirective')
    def show(directiveId: str):
        return present(Repository(settings).get(directiveId))

    @app.post('/v1/directives/{directiveId}/stop', response_model=Directive, status_code=202,
              responses={200:{'model':Directive}}, operation_id='stopDirective')
    def stop(directiveId: str, response: Response):
        row = Repository(settings).request_stop(directiveId)
        response.status_code = 200 if row['status'] in TERMINAL else 202
        return present(row)

    @app.get('/health/live', response_model=Live, operation_id='liveness')
    def live():
        return Live()

    @app.get('/health/ready', response_model=Ready, responses={503:{'model':Ready}}, operation_id='readiness')
    def ready(response: Response):
        try:
            Repository(settings)
            registry = True
        except (ManagerError, OSError, sqlite3.Error):
            registry = False
        supervisor = recent(settings) if registry else False
        healthy = registry and supervisor
        response.status_code = 200 if healthy else 503
        return Ready(ready=healthy, registry='available' if registry else 'unavailable',
                     supervisor='recent' if supervisor else 'unavailable', game=app.state.game)

    original_openapi = app.openapi
    def openapi():
        document = original_openapi()
        document.setdefault('components', {}).setdefault('securitySchemes', {})['GameBearer'] = {
            'type':'http', 'scheme':'bearer', 'description':'Secret du jeu vers le gestionnaire, distinct de apiKey.'}
        for path, methods in document['paths'].items():
            for operation in methods.values():
                operation['security'] = [] if path.startswith('/health/') else [{'GameBearer':[]}]
        document['info']['description'] = (
            'Gestionnaire Python sur un hôte distinct. /v1 est le protocole de contrôle ; info.version suit la version publique commune. '
            '202 confirme uniquement la persistance. Une répétition identique retourne 200 avec la même directive ; '
            'un contenu différent ou une flotte déjà réservée retourne 409. apiKey ne figure jamais dans les réponses. '
            'Les coordonnées sont relatives au secteur d’origine du propriétaire Others. Dates Unix UTC. '
            'Les routes de santé sont réservées au réseau d’exploitation. La disponibilité du jeu est informative, '
            'son interruption n’empêche pas l’admission durable. Corps JSON limité à 65536 octets. '
            'Un arrêt attend la fin du worker et ne retire pas les actions déjà acceptées par le jeu.')
        document['paths']['/v1/directives']['post']['responses']['202']['headers'] = {
            'Location': {'description':'URL relative de suivi de la directive.', 'schema':{'type':'string'}}}
        return document
    app.openapi = openapi
    return app
