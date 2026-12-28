"""État canonique de l'assaut, conservé dans le point de reprise de flotte."""

from dataclasses import dataclass, field


@dataclass
class Shot:
    target_id: str
    ship_id: str
    item_id: str


@dataclass
class AttackState:
    directive_id: str
    target: tuple[int, int, int]
    stage: str = 'deploying'
    phase: str = 'attack_deploying'
    current: tuple[int, int, int] | None = None
    retreat_origin: tuple[int, int, int] | None = None
    retreat_target: tuple[int, int, int] | None = None
    retreat_reason: str | None = None
    avoided_sectors: set[tuple[int, int, int]] = field(default_factory=set)
    shots: dict[str, Shot] = field(default_factory=dict)
    # Une tentative de réapprovisionnement possède sa propre identité persistante.
    transfers: dict[str, str] = field(default_factory=dict)
    sequence: int = 0


@dataclass
class MissionAttackState(AttackState):
    empty_since: float | None = None
    last_observation: float | None = None
