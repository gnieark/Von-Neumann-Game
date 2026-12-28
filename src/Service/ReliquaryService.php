<?php

declare(strict_types=1);

namespace VonNeumannGame\Service;

use VonNeumannGame\Config\Config;
use VonNeumannGame\Domain\{Manny, NeumannProbe, Player, ProbeItem, ProbeMessage};
use VonNeumannGame\I18n\ReliquaryText;
use VonNeumannGame\Repository\{PlayerRepository, ProbeDamageWarningRepository, ProbeMessageRepository, ReliquaryRepository};
use VonNeumannGame\Sector\{Planet, PlayerReferenceFrame, SectorContent, SectorCoordinates, SectorDriftingItem, SectorService};

final class ReliquaryService
{
    public const PLANET_PREFIX = 'reliquary-world-';

    public function __construct(
        private readonly ReliquaryRepository $deliveries,
        private readonly ProbeMessageRepository $messages,
        private readonly PlayerRepository $players,
        private readonly ProbeDamageWarningRepository $alerts,
        private readonly SectorService $sectors,
        private readonly array $config,
    ) {}

    public function contact(NeumannProbe $probe, Planet $planet, ?int $movementId): void
    {
        $sector = $probe->currentSector;
        $this->deliveries->atSource($sector, $planet->getId(), function (array $delivery) use ($probe, $planet, $movementId, $sector): void {
            $id = (int) $delivery['id'];
            $player = $probe->playerId;
            if ($delivery['status'] === 'failed' || $this->deliveries->participated($id, $player)) { return; }
            $contact = $this->deliveries->contact($id, $player);
            if ($contact === null && !$this->deliveries->destinationReady($id)) { return; }
            if ($contact && ($contact['informed_at'] !== null || $contact['decision'] === 'decline')) { return; }
            if ($contact && $contact['decision'] === 'later'
                && ($movementId === null || (int) $contact['last_movement_id'] >= $movementId)) { return; }
            if ($delivery['status'] === 'active') {
                $name = $this->players->findById((int) $delivery['volunteer_id'])?->username ?? '—';
                $this->send($probe->id, $sector, $planet->getId(), $planet->getName(), sprintf(ReliquaryText::VISITOR, $name));
                $this->deliveries->recordContact($id, $player, 'informed', $movementId);
                return;
            }
            if (isset($contact['message_id'])) {
                $old = $this->messages->findById((int) $contact['message_id']);
                if ($old?->recipientProbeId === $probe->id || ($old?->recipientProbeId !== null && $movementId === null)) { return; }
                $this->deliveries->closeForm((int) $contact['message_id']);
            }
            $message = $this->send($probe->id, $sector, $planet->getId(), $planet->getName(), ReliquaryText::OFFER, ReliquaryText::answers('en'));
            $this->deliveries->recordContact($id, $player, 'offered', $movementId, $message->id);
        });
    }

    public function reply(Player $player, ProbeMessage $source, string $value, callable $claim): ?array
    {
        return $this->deliveries->atSource($source->sector, $source->senderId, function (array $delivery) use ($player, $source, $value, $claim): ?array {
            $id = (int) $delivery['id'];
            $contact = $this->deliveries->contact($id, $player->id);
            if ($delivery['status'] !== 'available' || !$contact || (int) $contact['message_id'] !== $source->id) { return null; }
            $result = $claim();
            if ($result === null) { return null; }
            $this->deliveries->recordContact($id, $player->id, $value,
                $contact['last_movement_id'] === null ? null : (int) $contact['last_movement_id']);
            if ($value !== 'accept') { return $result; }

            $uid = 'itm_' . bin2hex(random_bytes(12));
            $this->deliveries->launch($id, $player->id, $uid);
            $object = SectorDriftingItem::reliquary($uid, Config::float($this->config, 'manny.cargoCapacity', Manny::CARGO_CAPACITY));
            $this->sectors->changeObjectsAfterCommit($source->sector, static fn(SectorContent $sector) => $sector->addObject($object));
            $relative = (new PlayerReferenceFrame($player->homeSector))->globalToRelative($this->deliveries->destination($id));
            $this->send($source->recipientProbeId, $source->sector, $source->senderId, $source->senderName,
                sprintf(ReliquaryText::ACCEPTED, '[' . implode(', ', $relative) . ']'));
            $this->alerts->createSectorObjectDetectedAlert($source->recipientProbeId, null, $source->sector, $object->getId(),
                'drifting_item', ProbeItem::RELIQUARY_NAME,
                sprintf(ReliquaryText::ALERT, $source->senderName));

            foreach ($this->deliveries->openForms($id) as $other) {
                $this->deliveries->closeForm((int) $other['message_id']);
                if ($other['recipient_probe_id'] !== null) {
                    $this->send((int) $other['recipient_probe_id'], $source->sector, $source->senderId, $source->senderName,
                        sprintf(ReliquaryText::VISITOR, $player->username));
                    $this->deliveries->recordContact($id, (int) $other['player_id'], 'superseded', null);
                }
            }
            return $result;
        });
    }

    private function send(int $probeId, SectorCoordinates $sector, string $planetId, ?string $name, string $body, array $answers = []): ProbeMessage
    {
        return $this->messages->createForEndpoints(ProbeMessage::ENDPOINT_PLANET, $planetId, $name, null,
            ProbeMessage::ENDPOINT_PROBE, (string) $probeId, null, $probeId, $sector, $body, $answers);
    }
}
