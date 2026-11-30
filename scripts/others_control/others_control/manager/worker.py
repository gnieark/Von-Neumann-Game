"""Boucle de contrôle réutilisable, sans CLI ni construction de stratégie."""

from __future__ import annotations

from dataclasses import dataclass
from math import isfinite
import time
from typing import Callable, Protocol

from others_control.config import ACTIVITY_REFRESH_SECONDS, IDLE_REFRESH_SECONDS
from others_control.game_api.errors import ApiContractError, ApiRequestError, ConfigurationError
from others_control.game_api.ports import OthersApi
from others_control.strategies.base import ControlStrategy


class WorkerJournal(Protocol):
    @property
    def next_poll_at(self) -> float | None: ...
    def poll_alerts(self, api: OthersApi) -> None: ...
    def close(self) -> None: ...


@dataclass(frozen=True)
class WorkerOptions:
    once: bool = False
    idle_refresh_seconds: float = IDLE_REFRESH_SECONDS
    activity_refresh_seconds: float = ACTIVITY_REFRESH_SECONDS

    def __post_init__(self) -> None:
        if not isfinite(self.idle_refresh_seconds) or self.idle_refresh_seconds < 30:
            raise ConfigurationError('L’intervalle général doit être fini et supérieur ou égal à 30 secondes.')
        if not isfinite(self.activity_refresh_seconds) or self.activity_refresh_seconds <= 0:
            raise ConfigurationError('L’intervalle d’activité doit être fini et strictement positif.')


def run_worker(
    controller: ControlStrategy, api: OthersApi, journal: WorkerJournal,
    options: WorkerOptions, *, logger: Callable[[str], None],
    monotonic: Callable[[], float] | None = None,
    sleep: Callable[[float], None] | None = None,
    on_retry: Callable[[float], None] = lambda _: None,
) -> int:
    """Exécute les cycles et ferme le journal, y compris pendant une reprise interrompue."""
    monotonic = monotonic or time.monotonic
    sleep = sleep or time.sleep
    try:
        retry_delay = 5.0
        summary_pending = True
        next_general_at = 0.0
        next_activity_at = 0.0
        while True:
            now = monotonic()
            general_cycle = now >= next_general_at
            result = None
            try:
                if summary_pending:
                    controller.log_fleet_summary()
                    summary_pending = False
                journal.poll_alerts(api)
                if general_cycle:
                    result = controller.run_cycle()
                elif now >= next_activity_at:
                    result = controller.run_activity_cycle()
                retry_delay = 5.0
            except ApiRequestError as error:
                if error.status in {401, 403, 404}:
                    logger(f'Erreur API définitive : {error}')
                    return 1
                delay = max(error.retry_after_seconds or 0.0, retry_delay,
                            30.0 if error.status == 429 else 0.0)
                logger(f'Erreur API temporaire : {error}. Nouvel essai dans {delay:.0f} s.')
                if options.once:
                    return 1
                on_retry(delay)
                sleep(delay)
                retry_delay = min(300.0, delay * 2)
                continue
            except (ApiContractError, ConfigurationError) as error:
                logger(f'Erreur : {error}')
                return 2
            except ConnectionError as error:
                logger(f'{error}. Nouvel essai dans {retry_delay:.0f} s.')
                if options.once:
                    return 1
                on_retry(retry_delay)
                sleep(retry_delay)
                retry_delay = min(options.activity_refresh_seconds,
                                  options.idle_refresh_seconds, retry_delay * 2)
                continue

            if options.once:
                return 0
            completed_at = monotonic()
            if general_cycle:
                next_general_at = completed_at + result.sleep_seconds(options.idle_refresh_seconds)
                next_activity_at = completed_at + options.activity_refresh_seconds
            elif result is not None:
                next_activity_at = completed_at + options.activity_refresh_seconds
            deadlines = [next_general_at, next_activity_at]
            poll_at = journal.next_poll_at
            if poll_at is not None:
                deadlines.append(poll_at)
            delay = max(0.0, min(deadlines) - completed_at)
            logger(
                f'Prochaine détection d’activité dans {max(0.0, next_activity_at - completed_at):.0f} s ; '
                f'prochain contrôle général dans {max(0.0, next_general_at - completed_at):.0f} s.'
            )
            sleep(delay)
    except KeyboardInterrupt:
        logger('Arrêt demandé.')
        return 0
    finally:
        journal.close()
