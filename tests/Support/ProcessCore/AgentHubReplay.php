<?php

declare(strict_types=1);

namespace Tests\Support\ProcessCore;

use App\Services\Procurement\ControLlm\AgentHub\AgeltoAgentHubClient;
use App\Services\Procurement\ControLlm\AgentHub\AgentHubReceiptPolicy;
use App\Services\Procurement\ControLlm\AgentHub\AgentHubWireCodec;
use ControLlm\Application\Schema\CanonicalJson;
use ControLlm\Domain\Enums\OperationPurpose;
use ControLlm\Domain\Enums\ReceiptOutcome;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Http;
use Opis\JsonSchema\CompliantValidator;
use PHPUnit\Framework\Assert;

final class AgentHubReplay
{
    public const string ORIGIN = 'https://agenthub.invalid';

    public static function read(string $file): string
    {
        $body = file_get_contents(base_path('tests/Fixtures/Llm/AgentHub/'.$file));
        Assert::assertIsString($body);

        return $body;
    }

    public static function exchange(string $method, string $path, mixed $body = null, ?string $type = null): Response
    {
        Assert::assertSame($path === '/v1/files' ? 'POST' : 'GET', $method);
        $request = Http::baseUrl(self::ORIGIN);
        if ($body !== null) {
            Assert::assertIsString($body);
            Assert::assertIsString($type);
            $request->withBody($body, $type);
        }

        return $request->send($method, $path);
    }

    public static function receipt(string $scenario, string $job): Response
    {
        $path = self::ORIGIN.'/v1/jobs/'.$job.'/receipt';
        Http::fake([$path => Http::response(self::read($scenario.'.receipt.json'), 200, ['Content-Type' => 'application/json'])]);
        $response = (new AgeltoAgentHubClient)->getReceipt(self::exchange(...), $job);
        $schema = CanonicalJson::decodeObject((string) file_get_contents(base_path('tests/Fixtures/Llm/agenthub_terminal_receipt.v1.schema.json')));
        Assert::assertTrue((new CompliantValidator)->validate($response->object(), $schema)->isValid(), $scenario);
        Assert::assertSame($job, $response->json('job_id'));

        return $response;
    }

    public static function completed(string $scenario, string $job, ?string $requestHash = null): string
    {
        $receipt = self::receipt($scenario, $job);
        Assert::assertSame('COMPLETED', $receipt->json('status'));
        if ($requestHash !== null) {
            Assert::assertSame($requestHash, $receipt->json('request_sha256'));
        }
        $hash = $receipt->json('result_sha256');
        Assert::assertIsString($hash);

        $path = self::ORIGIN.'/v1/jobs/'.$job.'/result';
        Http::fake([$path => Http::response(self::read($scenario.'.result.json'), 200, ['Content-Type' => 'application/json'])]);
        $response = (new AgeltoAgentHubClient)->getResult(self::exchange(...), $job);
        $raw = (new AgentHubWireCodec)->verifiedResult($response->body(), $job, $hash);
        Assert::assertNotNull($raw, 'Результат не соответствует квитанции '.$scenario);

        $policy = new AgentHubReceiptPolicy(static fn (): bool => false);
        $assessment = $policy->assess(OperationPurpose::Generate, $receipt->status(), self::envelope($receipt, $raw));
        Assert::assertSame(ReceiptOutcome::Success, $assessment->outcome);
        Assert::assertSame('STOP', $assessment->finishReason);
        Assert::assertSame(320, $assessment->usage?->output);

        return $raw;
    }

    public static function envelope(Response $receipt, ?string $result): string
    {
        return CanonicalJson::encode(['receipt' => $receipt->body(), 'result' => $result, 'failover_policy' => 'none']);
    }
}
