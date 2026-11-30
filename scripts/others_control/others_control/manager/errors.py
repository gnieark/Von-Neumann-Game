"""Erreurs stables du gestionnaire ; aucun corps de requête dans leurs messages."""

class ManagerError(RuntimeError):
    def __init__(self, code: str):
        super().__init__(code)
        self.code = code

class StopRequested(BaseException):
    """Arrêt coopératif, jamais absorbé par les reprises réseau."""
