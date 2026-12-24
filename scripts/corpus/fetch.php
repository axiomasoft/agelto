<?php

declare(strict_types=1);

use App\Dto\Procurement\Acquisition\Fetch\FetchBlocked;
use App\Dto\Procurement\Network\Control\OutboundExecutionContext;
use App\Dto\Procurement\Network\Control\OutboundRequestPlan;
use App\Dto\Procurement\Network\Http\BinaryBodyArtifact;
use App\Dto\Procurement\Network\Http\HttpRequestPayload;
use App\Dto\Procurement\Network\Http\SafeUrl;
use App\Dto\Procurement\Network\Http\TransferBudget;
use App\Dto\Procurement\Network\Outcome\TransportSucceeded;
use App\Dto\Procurement\Platform\Definition\CanonicalOrigin;
use App\Dto\Procurement\Process\Inputs\DownloadInput;
use App\Dto\Procurement\Process\Primitives\ContentHash;
use App\Dto\Procurement\Process\Primitives\ProcessUuid;
use App\Enums\Procurement\Network\OutboundOperationKind;
use App\Repositories\Procurement\Process\Support\LedgerRow;
use App\Services\Procurement\Document\CatalogDocumentAccess;
use App\Services\Procurement\Network\StandaloneOutboundRunner;
use App\Services\Procurement\Network\UrlPolicy;
use App\Services\Procurement\Proxyma\Caller\CallerGate;
use App\Services\Procurement\Proxyma\Caller\CallerOutbound;
use App\Services\Procurement\Proxyma\Caller\CallerSendFacts;
use App\Services\Procurement\Proxyma\Catalog\ProfileResolver;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;

require 'vendor/autoload.php';
(require 'bootstrap/app.php')->make(Kernel::class)->bootstrap();

if (config('database.connections.pgsql.host') !== '/var/run/postgresql'
    || DB::scalar('select current_database()') !== 'corpus_fetch') {
    exit(1);
}

$doc = json_decode(stream_get_contents(STDIN), true, 12, JSON_THROW_ON_ERROR);
if ($doc['platform_code'] !== 'eis' || ! is_int($doc['id']) || $doc['id'] < 1) {
    exit(1);
}
$platform = DB::table('prc_platforms')->where('code', 'eis')->sole()->id;
$row = LedgerRow::one('SELECT ?::text AS title, ?::text AS descriptor, ?::int AS access_schema_version,
    ?::int AS access_descriptor_version, ?::text AS access_hash, ?::text AS platform_code, ?::bigint AS platform_id,
    ?::text AS procurement_detail_url, ?::text AS procurement_identity_value,
    ?::text AS procurement_procedure_type, ?::text AS procurement_procedure_type_raw', [
    $doc['title'], $doc['descriptor'], $doc['access_schema_version'], $doc['access_descriptor_version'],
    $doc['access_hash'], $doc['platform_code'], $platform, $doc['procurement_detail_url'],
    $doc['procurement_identity_value'], $doc['procurement_procedure_type'], $doc['procurement_procedure_type_raw'],
]);
$plan = app(CatalogDocumentAccess::class)->resolveFromCatalog(new DownloadInput(
    $doc['id'], new ProcessUuid($doc['intent_id']), $doc['head_generation'], new ContentHash($doc['access_hash']),
), $row, false);
if ($plan instanceof FetchBlocked) {
    exit(1);
}
$policy = new UrlPolicy(array_map(static fn (string $host) => CanonicalOrigin::of('https', $host),
    config()->array('platforms.eis.documents_allowed_hosts')));
$request = $plan->request;
$max = $request->profile->maxEntityBytes;
if (! $policy->allows($request->url) || $max > config('documents.download.max_bytes')) {
    exit(1);
}
$routes = app(ProfileResolver::class)->profileByKey(config()->string('platforms.eis.stage_route_profiles.download'));
$probe = CallerSendFacts::needsProbe($routes, $request->targetId->value);
$headers = ['user-agent' => config()->string('outbound.http.user_agent'), 'accept' => '*/*'];
if ($plan->refererUrl !== null && $policy->allows(new SafeUrl($plan->refererUrl))) {
    $headers['referer'] = $plan->refererUrl;
}
$bounded = new OutboundRequestPlan($request->physicalRequestId, $request->targetId, $request->method,
    $request->url, $request->profile, $request->trafficClass, $request->idempotency, sendLimit: 1, timeoutSeconds: 40);
$operation = null;
$result = app(StandaloneOutboundRunner::class)->run('corpus.download', $platform,
    ['system', 'documents', 'documents:stage:download'], 90, $request->url->hash(),
    function (OutboundExecutionContext $context) use (&$operation, $bounded, $routes, $policy, $max, $headers) {
        $operation = $context->lease()->id->value;

        return app(CallerOutbound::class)->execute($bounded, $context, new CallerGate($routes), $policy,
            new TransferBudget($max, $max), new HttpRequestPayload($headers));
    }, kind: $probe ? OutboundOperationKind::Probe : OutboundOperationKind::Standalone);
$report = ['attempts' => CallerSendFacts::operationSends($operation)];
if (! $result instanceof TransportSucceeded) {
    $report['http'] = $result->finalResponse?->status ?? $result->partialResponse->status ?? null;
    echo json_encode($report + ['status' => $result->reason->value], JSON_THROW_ON_ERROR);
    exit;
}
$response = $result->response;
$body = $response->body;
$report['http'] = $response->status;
if ($response->status !== 200 || ! $body instanceof BinaryBodyArtifact || $body->bytes < 1 || $body->bytes > $max
    || $response->header('Content-Range') !== null) {
    echo json_encode($report + ['status' => 'response_rejected'], JSON_THROW_ON_ERROR);
    exit;
}
$file = Storage::disk($body->artifact->disk)->path($body->artifact->key);
$sha = hash_file('sha256', $file);
if ($sha !== $body->artifact->sha256->hex || filesize($file) !== $body->bytes) {
    exit(1);
}
$prefix = file_get_contents($file, false, null, 0, 8192);
if (preg_match('~<(!doctype html|html|head|body|script)\b~i', $prefix)
    || preg_match('~^(text/html|application/json)~i', $response->header('Content-Type') ?? '')) {
    echo json_encode($report + ['status' => 'unexpected_content'], JSON_THROW_ON_ERROR);
    exit;
}
$disposition = $response->header('Content-Disposition') ?? '';
if (preg_match('~filename\*?\s*=\s*(?:UTF-8\x27\x27)?["]?([^";\r\n]+)~i', $disposition, $matches)) {
    $report['same_name'] = rawurldecode(trim($matches[1])) === $plan->filename;
}
if (! copy($file, '/output/'.$doc['id'])) {
    exit(1);
}
echo json_encode($report + ['status' => 'received', 'sha256' => $sha, 'bytes' => $body->bytes], JSON_THROW_ON_ERROR);
