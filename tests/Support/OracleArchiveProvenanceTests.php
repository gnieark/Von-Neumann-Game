<?php
declare(strict_types=1);

use VonNeumannGame\Domain\ProbeItem;
use VonNeumannGame\Sector\Planet;
use VonNeumannGame\Sector\SectorContent;
use VonNeumannGame\Sector\SectorDriftingItem;

// Included by ApiTests.php with its isolated Oracle world and repositories.
$otherOracleSector = $oracleSector->add(1, 1, 0);
$otherOraclePlanet = new Planet('oracle-second-origin', 'Second civilization', 'frozen', 1.0, 1.0, true, 0.6, [], intelligentLife: true);
$thirdOraclePlanet = new Planet('oracle-third-origin', 'Third civilization', 'frozen', 1.0, 1.0, true, 0.6, [], intelligentLife: true);
$saveSectorFixture(new SectorContent($otherOracleSector, [$otherOraclePlanet, $thirdOraclePlanet]));
$otherOracleMission = $oracleMissionService->startIntelligentLifeScenario($oracleProbe, $otherOracleSector, $otherOraclePlanet);
$thirdOracleMission = $oracleMissionService->startIntelligentLifeScenario($oracleProbe, $otherOracleSector, $thirdOraclePlanet);
$otherArchive = array_replace($archiveItem, ['uid' => 'second-world-a', 'metadata' => ['originPlanetId' => $otherOraclePlanet->getId()]]);
$thirdArchive = array_replace($archiveItem, ['uid' => 'third-world-a', 'metadata' => ['originPlanetId' => $thirdOraclePlanet->getId()]]);
$dropMixed = fn(array $cargo) => $oracleMissionService->handleOracleBiologicalArchiveDrop($oracleSecondProbe, $oracleDestinationContent, $oracleDestinationPlanet, $oraclePlayer->id, 'mixed-world-drop', $cargo);
$mixed = $dropMixed([$otherArchive, $thirdArchive]);
$test->assertEquals([1, 1], array_column($mixed, 'delivered'), 'mixed container credits one archive to each source mission');
$test->assertEquals(2, $missions->findByUidForPlayer($oraclePlayer->id, $oracleMission->uid)->metadata['deliveredBiologicalArchives'], 'oldest Oracle awaiting return does not absorb newer archives');
$test->assertEquals([1, 1], array_column($dropMixed([$otherArchive, $thirdArchive]), 'delivered'), 'replaying a deposit cannot count the same archive twice');
$priorPartial = $missions->findByUidForPlayer($oraclePlayer->id, $thirdOracleMission->uid)->metadata;
$oracleMissionService->handleOracleBiologicalArchiveDrop($oracleSecondProbe, $oracleDestinationContent, $thirdOraclePlanet, $oraclePlayer->id, 'duplicate-invalid-target', [$thirdArchive]);
$test->assertEquals($priorPartial, $missions->findByUidForPlayer($oraclePlayer->id, $thirdOracleMission->uid)->metadata, 'replayed archive cannot rewrite the destination or invalidate a partial delivery');
$secondDestination = new Planet('oracle-another-destination', 'Second home', 'terrestrial', 1.0, 1.0, true, 0.9, []);
$oracleMissionService->handleOracleBiologicalArchiveDrop($oracleSecondProbe, $oracleDestinationContent, $secondDestination, $oraclePlayer->id, 'second-world-drop', [array_replace($otherArchive, ['uid' => 'second-world-b'])]);
$test->assertEquals(2, $missions->findByUidForPlayer($oraclePlayer->id, $otherOracleMission->uid)->metadata['deliveredBiologicalArchives'], 'two suitable destination planets may complete the same delivery');
$test->assertEquals(1, $missions->findByUidForPlayer($oraclePlayer->id, $thirdOracleMission->uid)->metadata['deliveredBiologicalArchives'], 'other civilization remains partially delivered');
$dropMixed([array_replace($otherArchive, ['uid' => 'second-world-extra'])]);
$test->assertEquals(['second-world-a', 'second-world-b'], $missions->findByUidForPlayer($oraclePlayer->id, $otherOracleMission->uid)->metadata['deliveredArchiveUids'], 'extra archives do not change a fully delivered mission');
$unknownArchive = array_replace($archiveItem, ['uid' => 'unknown-world', 'metadata' => ['originPlanetId' => 'unknown-world']]);
$test->assertEquals('unmatched', $dropMixed([$unknownArchive])[0]['status'], 'unknown provenance never credits an unrelated mission');
$test->assertEquals(1, $missions->findByUidForPlayer($oraclePlayer->id, $thirdOracleMission->uid)->metadata['deliveredBiologicalArchives'], 'unmatched archives leave other progress unchanged');

// Same-sector drifting objects keep distinct origins through serialization and quantity updates.
$driftingA = $sectorService->getOrCreateSector($otherOracleSector)->findObjectById(SectorDriftingItem::objectIdForItemType(ProbeItem::TYPE_BIOLOGICAL_ARCHIVE, $otherOraclePlanet->getId()));
$driftingB = $sectorService->getOrCreateSector($otherOracleSector)->findObjectById(SectorDriftingItem::objectIdForItemType(ProbeItem::TYPE_BIOLOGICAL_ARCHIVE, $thirdOraclePlanet->getId()));
$test->assert($driftingA instanceof SectorDriftingItem && $driftingB instanceof SectorDriftingItem && $driftingA->getId() !== $driftingB->getId(), 'two civilizations in one sector keep separate drifting archives');
$test->assertEquals($otherOraclePlanet->getId(), SectorDriftingItem::fromArray($driftingA->withQuantity(1)->toArray())->getOriginPlanetId(), 'quantity changes and sector serialization preserve provenance');

$cargoService = new \VonNeumannGame\Service\MannyCargoService($mannies, $sectorService, $storage);
$salvageProbe = $probes->createForPlayer($oraclePlayer->id, 'Provenance salvage', $otherOracleSector);
$storage->initializeProbeStorage($salvageProbe);
$reservedArchive = $cargoService->reserveDriftingItemForSalvage($salvageProbe, $driftingA);
$test->assertEquals($otherOraclePlanet->getId(), $reservedArchive['originPlanetId'], 'salvage reservation retains source world');
$salvageManny = $mannies->findByProbeId($oracleProbe->id)[0];
$cargoService->deliverReservedSalvageItems($salvageProbe, $salvageManny, ['reservedItem' => $reservedArchive]);
$salvagedArchives = array_values(array_filter($items->findByProbeId($salvageProbe->id), fn($item) => $item->type === ProbeItem::TYPE_BIOLOGICAL_ARCHIVE));
$test->assertEquals($otherOraclePlanet->getId(), $salvagedArchives[0]->metadata['originPlanetId'], 'archive reaches inventory with its source world');
$test->assertEquals($otherOraclePlanet->getId(), $salvagedArchives[0]->inventoryItem()->metadata['originPlanetId'], 'public inventory exposes provenance without coordinates');
$reservedThird = $cargoService->reserveDriftingItemForSalvage($salvageProbe, $driftingB);
$salvageManny->sector = $otherOracleSector;
$salvageManny->taskPayload = ['reservedItem' => $reservedThird];
$cargoService->restoreReservedSalvageItem($salvageManny);
$restoredThird = $sectorService->getOrCreateSector($otherOracleSector)->findObjectById($driftingB->getId());
$test->assertEquals(2, $restoredThird?->getQuantity(), 'cancelled salvage restores archives to their own drifting pile');
$test->assertEquals($thirdOraclePlanet->getId(), $restoredThird?->getOriginPlanetId(), 'cancelled salvage preserves the civilization');

$oracleApi = (new ReflectionMethod($kernel, 'missionArray'))->invoke($kernel, $oraclePlayer, $missions->findByUidForPlayer($oraclePlayer->id, $otherOracleMission->uid));
$test->assertEquals('awaiting_return', $oracleApi['metadata']['archiveDeliveryState'], 'API distinguishes delivery from Oracle activation');
$test->assert(!isset($oracleApi['metadata']['deliveredArchiveUids']), 'internal delivery receipts are not part of public mission metadata');
$test->assertEquals((new \VonNeumannGame\Sector\PlayerReferenceFrame($oraclePlayer->homeSector))->globalToRelative($oracleDestinationSector), $oracleApi['metadata']['destinationSector']['relative'], 'Oracle destination is exposed only in player-relative coordinates');
