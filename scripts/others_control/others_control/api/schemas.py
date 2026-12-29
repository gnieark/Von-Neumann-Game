from typing import Annotated, Literal
from pydantic import BaseModel, ConfigDict, Field, SecretStr, model_validator

API_VERSION = '161'


class StrictModel(BaseModel):
    model_config = ConfigDict(extra='forbid', strict=True)


class Relative(StrictModel):
    x: Annotated[int, Field(ge=-2147483647, le=2147483647)]
    y: Annotated[int, Field(ge=-2147483647, le=2147483647)]
    z: Annotated[int, Field(ge=-2147483647, le=2147483647)]

    @model_validator(mode='after')
    def parity(self):
        if (self.x + self.y + self.z) % 2:
            raise ValueError('invalid_fcc_parity')
        return self


class Sector(StrictModel):
    frame: Literal['owner_home']
    relative: Relative


class DirectiveInput(StrictModel):
    apiKey: Annotated[SecretStr, Field(min_length=1, max_length=4096)]
    fleetId: Annotated[str, Field(pattern=r'^fleet_[A-Za-z0-9_-]{1,100}$')]
    type: Literal['defense_etoile', 'attaque_brutale', 'attaque_brutale_avec_desengagement']
    targetSector: Sector

    def payload(self):
        return {**self.model_dump(), 'apiKey': self.apiKey.get_secret_value()}


class ErrorDetail(StrictModel):
    code: str
    message: str


class ErrorResponse(StrictModel):
    error: ErrorDetail


class Directive(StrictModel):
    directiveId: str
    fleetId: str
    type: Literal['defense_etoile', 'attaque_brutale', 'attaque_brutale_avec_desengagement']
    status: Literal['queued','starting','running','retry_wait','blocked','stopping','stopped','failed','succeeded']
    phase: str
    targetSector: Sector
    currentSector: Sector | None
    stopRequested: bool
    createdAt: float = Field(description='Unix timestamp in seconds, UTC.')
    updatedAt: float
    heartbeatAt: float | None
    progressAt: float | None
    nextRetryAt: float | None
    attempts: int
    error: ErrorDetail | None


class DirectivePage(StrictModel):
    directives: list[Directive]
    nextOffset: int | None


class Live(StrictModel):
    status: Literal['alive'] = 'alive'


class Ready(StrictModel):
    apiVersion: int = int(API_VERSION)
    ready: bool
    registry: Literal['available','unavailable']
    supervisor: Literal['recent','unavailable']
    game: Literal['unknown','available','unavailable']


def present(row):
    return Directive(
        directiveId=row['id'], fleetId=row['fleet_id'], type=row['strategy'],
        status=row['status'], phase=row['phase'], targetSector=row['targetSector'],
        currentSector=row.get('currentSector'), stopRequested=bool(row['stop_requested']),
        createdAt=row['created_at'], updatedAt=row['updated_at'], heartbeatAt=row['heartbeat_at'],
        progressAt=row['progress_at'], nextRetryAt=row['next_retry_at'] or None, attempts=row['attempts'],
        error=ErrorDetail(code=row['phase'], message='Consultez la phase de la directive.')
              if row['status'] in {'blocked','failed','retry_wait'} else None,
    )
