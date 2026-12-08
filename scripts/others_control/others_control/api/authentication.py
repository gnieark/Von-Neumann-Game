"""Authentification avant lecture du corps ; limites et erreurs sans données entrantes."""
import hmac
import ipaddress
from starlette.responses import JSONResponse


def error(status, code):
    headers = {'WWW-Authenticate': 'Bearer'} if status == 401 else {}
    return JSONResponse({'error': {'code': code, 'message': 'La requête ne peut pas être traitée.'}},
                        status_code=status, headers=headers)


class Guard:
    def __init__(self, app, state):
        self.app, self.state = app, state

    async def __call__(self, scope, receive, send):
        if scope['type'] != 'http':
            return await self.app(scope, receive, send)
        headers = scope.get('headers', [])
        path = scope['path']
        if path.startswith('/health/'):
            try:
                allowed = ipaddress.ip_address(scope['client'][0]).is_loopback
            except (ValueError, TypeError):
                allowed = False
            if not allowed:
                return await error(403, 'health_access_denied')(scope, receive, send)
        else:
            credentials = [v for k,v in headers if k.lower() == b'authorization']
            expected = getattr(self.state, 'token', None)
            if expected is None:
                return await error(503, 'authentication_unavailable')(scope, receive, send)
            if len(credentials) != 1 or not hmac.compare_digest(credentials[0], b'Bearer ' + expected):
                return await error(401, 'unauthorized')(scope, receive, send)
        body = bytearray()
        while True:
            message = await receive()
            if message['type'] == 'http.disconnect':
                return
            body.extend(message.get('body', b''))
            if len(body) > 65536:
                return await error(413, 'request_too_large')(scope, receive, send)
            if not message.get('more_body', False):
                break
        if body and dict(headers).get(b'content-type', b'').split(b';')[0].strip().lower() != b'application/json':
            return await error(415, 'json_required')(scope, receive, send)
        used = False
        async def replay():
            nonlocal used
            if not used:
                used = True
                return {'type':'http.request', 'body':bytes(body), 'more_body':False}
            return await receive()
        started = False
        async def safe_send(message):
            nonlocal started
            if message['type'] == 'http.response.start':
                started = True
                message.setdefault('headers', []).append((b'cache-control', b'no-store'))
            await send(message)
        try:
            await self.app(scope, replay, safe_send)
        except Exception:
            # Do not log exception text, headers or validation input containing credentials.
            if not started:
                await error(500, 'internal_error')(scope, replay, safe_send)
