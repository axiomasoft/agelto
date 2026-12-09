<?php

declare(strict_types=1);

namespace App\Integrations\Sprintbox\Resources;

use App\Integrations\Sprintbox\Dto\DistributiveDto;
use App\Integrations\Sprintbox\Dto\ServiceDto;
use App\Integrations\Sprintbox\SprintboxClient;

readonly class CatalogResource
{
    public function __construct(
        private SprintboxClient $client,
    ) {}

    /**
     * Список доступных услуг/тарифов (`services/list`).
     *
     * @return list<ServiceDto>
     */
    public function services(): array
    {
        $data = $this->client->post('services/list');
        $services = [];

        foreach ($data as $item) {
            if (is_array($item)) {
                /** @var array<string, mixed> $item */
                $services[] = ServiceDto::fromArray($item);
            }
        }

        return $services;
    }

    /**
     * Список доступных дистрибутивов ОС (`distributives/list`).
     *
     * @return list<DistributiveDto>
     */
    public function distributives(): array
    {
        $data = $this->client->post('distributives/list');
        $distributives = [];

        foreach ($data as $item) {
            if (is_array($item)) {
                /** @var array<string, mixed> $item */
                $distributives[] = DistributiveDto::fromArray($item);
            }
        }

        return $distributives;
    }
}
