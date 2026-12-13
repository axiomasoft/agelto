<?php

declare(strict_types=1);

use App\Dto\Procurement\Network\Http\HttpRequestPayload;
use App\Dto\Procurement\Network\Http\SafeUrl;
use App\Dto\Procurement\Network\Http\TransferBudget;
use App\Services\Procurement\Network\UrlPolicy;
use App\Services\Procurement\Proxyma\Caller\CallerGate;
use App\Services\Procurement\Proxyma\Caller\CallerOutbound;
use App\Services\Procurement\Proxyma\Catalog\ProfileBindings;
use Tests\Support\ProcessCore\Http\TransportFixtures;

test('пустое чтение без EOF останавливает подготовку тела до выдачи разрешения', function (): void {
    $wrapper = new class
    {
        public mixed $context;

        private bool $read = false;

        public function stream_open(): bool
        {
            return true;
        }

        /** @return array{size: int} */
        public function stream_stat(): array
        {
            return ['size' => 1];
        }

        public function stream_seek(): bool
        {
            return true;
        }

        public function stream_tell(): int
        {
            return 0;
        }

        public function stream_eof(): bool
        {
            return false;
        }

        public function stream_read(): string
        {
            if ($this->read) {
                throw new LogicException('Повторное чтение зависшего потока.');
            }
            $this->read = true;

            return '';
        }
    };
    if (! stream_wrapper_register('stalledpayload', $wrapper::class)) {
        throw new LogicException('Не удалось зарегистрировать тестовый поток.');
    }
    $stream = null;
    try {
        $stream = fopen('stalledpayload://input', 'rb');
        $payload = new HttpRequestPayload(bodyStream: $stream, bodyLength: 1);
        $url = new SafeUrl('https://example.test/fixture');
        expect(fn () => (new CallerOutbound)->execute(
            TransportFixtures::plan($url), TransportFixtures::context(), new CallerGate(new ProfileBindings([])),
            new UrlPolicy([$url->origin]), new TransferBudget(1024, 1024), $payload,
        ))->toThrow(InvalidArgumentException::class, 'Unable to read request body stream.');
    } finally {
        if (is_resource($stream)) {
            fclose($stream);
        }
        stream_wrapper_unregister('stalledpayload');
    }
});
