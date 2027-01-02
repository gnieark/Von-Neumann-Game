<?php

declare(strict_types=1);

namespace VonNeumannGame\FrontRoute;

use VonNeumannGame\AppFactory;
use VonNeumannGame\I18n\Translator;
use VonNeumannGame\Repository\NeumannProbeRepository;
use VonNeumannGame\View\TplBlock;

final class FrontRouteLogbook extends FrontRoute
{
    private string $origin;
    private ?int $reader;

    public function __construct(private readonly string $projectRoot, array $query)
    {
        $this->origin = ($query['from'] ?? null) === 'sensors' ? 'sensors' : 'scut';
        $this->reader = null;
        if (array_key_exists('readerProbeId', $query)) {
            $id = $query['readerProbeId'];
            $this->reader = is_string($id) && ctype_digit($id) ? (int) filter_var($id, FILTER_VALIDATE_INT) : 0;
        }
    }

    public function readerId(): ?int
    {
        return $this->reader;
    }

    public function handle(string $method, string $routePath, ?string $bearer, string $language): void
    {
        header('Cache-Control: private, no-store');
        $factory = new AppFactory($this->projectRoot);
        $db = $factory->pdo();
        $player = $factory->authService($db)->getPlayerFromBearerToken($bearer);
        if ($player === null) {
            http_response_code(401);
            return;
        }

        $authorId = filter_var(basename($routePath), FILTER_VALIDATE_INT);
        $readerId = $this->selectedProbeId ?? $player->defaultProbeId;
        if (!$authorId || !$readerId) {
            http_response_code(400);
            return;
        }

        // Reuse the authorized first block. The ordinary probe check would only check the reader.
        $path = "/api/probe/$authorId/logbook-pages?readerProbeId=$readerId";
        $list = $factory->apiKernel($db, $language)->handle('GET', $path, ['Authorization' => $bearer]);
        $initial = ['status' => $list->status];
        if ($list->status === 200) {
            $author = (new NeumannProbeRepository($db))->findById($authorId);
            if ($author === null) {
                $initial = ['status' => 404];
            } elseif ($author->playerId === $player->id) {
                header("Location: /$authorId#probe-logbook", true, 303);
                return;
            } else {
                $initial += ['name' => $author->name, 'list' => $list->body];
            }
        }
        http_response_code($initial['status']);
        $translator = new Translator($language);
        $tpl = new TplBlock();
        $tpl->addPrefixedVars('t', $translator->allEscaped());
        $tpl->addVars([
            'author' => (string) $authorId,
            'reader' => (string) $readerId,
            'origin' => $this->origin,
            'returnLabel' => self::e($translator->get($this->origin === 'sensors' ? 'logbookBackSensors' : 'logbookBackScut')),
            // Encode braces as well, so literal template expressions survive the outer template.
            'initial' => str_replace('{', '&#123;', self::e(json_encode($initial, JSON_THROW_ON_ERROR))),
        ]);
        echo $this->renderMainPage($tpl->applyTplFile(dirname(__DIR__, 2) . '/templates/logbook.html'), $bearer, $language);
    }

    public function getPageTitle(?string $bearer, string $language): string
    {
        return 'Von Neumann Game - ' . self::e((new Translator($language))->get('logbookEmptyTitle'));
    }

    public function getCustomJs(): string
    {
        return '<script src="/assets/logbook.js?v=' . (defined('ASSET_VERSION') ? ASSET_VERSION : '') . '" defer></script>';
    }
}
