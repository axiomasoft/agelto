<?php

declare(strict_types=1);

use App\Dto\Procurement\Acquisition\Fetch\FetchBlocked;
use App\Dto\Procurement\Platform\Definition\SourceTargetDefinition;
use App\Dto\Procurement\Platform\Identity\PlatformCode;
use App\Dto\Procurement\Process\Inputs\DownloadInput;
use App\Dto\Procurement\Process\Primitives\ContentHash;
use App\Dto\Procurement\Process\Primitives\ProcessUuid;
use App\Repositories\Procurement\Process\Support\LedgerRow;
use App\Services\Procurement\Document\CatalogDocumentAccess;
use App\Services\Procurement\Network\UrlPolicy;
use App\Services\Procurement\Platform\PlatformRegistry;
use Illuminate\Contracts\Console\Kernel;

require 'vendor/autoload.php';
(require 'bootstrap/app.php')->make(Kernel::class)->bootstrap();

// Only for materializing LedgerRow via parameterized SELECT. No PostgreSQL socket is mounted.
config(['database.default' => 'sqlite']);
if (config('database.default') !== 'sqlite' || config('database.connections.sqlite.database') !== ':memory:') {
    exit(1);
}

$snapshot = json_decode(stream_get_contents(STDIN), true, 12, JSON_THROW_ON_ERROR);
$targets = [];
foreach ($snapshot['targets'] as $target) {
    if ($target['endpoint_policy_schema_version'] !== SourceTargetDefinition::ENDPOINT_POLICY_SCHEMA_VERSION
        || json_decode($target['endpoint_policy'], true, 16, JSON_THROW_ON_ERROR)['origin'] !== $target['canonical_origin']) {
        continue;
    }
    $targets[$target['platform_id']][$target['canonical_origin']][] = LedgerRow::one(
        'SELECT ? AS id, ? AS endpoint_policy', [$target['id'], $target['endpoint_policy']],
    );
}

$registry = app(PlatformRegistry::class);
$access = app(CatalogDocumentAccess::class);
foreach ($snapshot['documents'] as $document) {
    $id = $document['id'];
    if (! isset($document['descriptor'], $document['platform_code'])) {
        echo "{$id},no_live_descriptor,\n";

        continue;
    }
    if (! isset($document['intent_id'], $document['access_hash'])) {
        echo "{$id},no_intent,\n";

        continue;
    }
    try {
        $definition = $registry->get(new PlatformCode($document['platform_code']));
        $row = LedgerRow::one('SELECT ? AS title, ? AS descriptor, ? AS access_schema_version,
            ? AS access_descriptor_version, ? AS access_hash, ? AS platform_code,
            ? AS procurement_detail_url, ? AS procurement_identity_value,
            ? AS procurement_procedure_type, ? AS procurement_procedure_type_raw', [
            $document['title'], $document['descriptor'], $document['access_schema_version'],
            $document['access_descriptor_version'], $document['access_hash'], $document['platform_code'],
            $document['procurement_detail_url'], $document['procurement_identity_value'],
            $document['procurement_procedure_type'], $document['procurement_procedure_type_raw'],
        ]);
        $plan = $access->resolveFromCatalog(new DownloadInput(
            $id, new ProcessUuid($document['intent_id']), $document['head_generation'],
            new ContentHash($document['access_hash']),
        ), $row, false, $targets[$document['platform_id']] ?? []);
        if ($plan instanceof FetchBlocked) {
            echo "{$id},{$plan->reason->value},\n";

            continue;
        }
        $url = $plan->request->url;
        $max = $plan->request->profile->maxEntityBytes;
        if ($url->origin->scheme !== 'https' || $url->origin->port !== 443
            || ! (new UrlPolicy($definition->sourceTargets->origins()))->allows($url)
            || ! in_array($url->origin->host, config("platforms.{$document['platform_code']}.documents_allowed_hosts", []), true)) {
            echo "{$id},url_policy_denied,\n";
        } elseif ($max > config('documents.download.max_bytes')) {
            echo "{$id},profile_limit,\n";
        } else {
            echo "{$id},planned_offline,{$max}\n";
        }
    } catch (LogicException|JsonException|ValueError) {
        echo "{$id},invalid_descriptor_or_profile,\n";
    }
}
