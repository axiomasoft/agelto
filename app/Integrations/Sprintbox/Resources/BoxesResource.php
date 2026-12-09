<?php

declare(strict_types=1);

namespace App\Integrations\Sprintbox\Resources;

use App\Integrations\Sprintbox\Dto\AsyncTaskDto;
use App\Integrations\Sprintbox\Dto\BoxDto;
use App\Integrations\Sprintbox\SprintboxClient;

readonly class BoxesResource
{
    public function __construct(
        private SprintboxClient $client,
    ) {}

    /**
     * Список всех боксов на аккаунте (`boxes/list`).
     *
     * @return list<BoxDto>
     */
    public function list(): array
    {
        $data = $this->client->post('boxes/list');
        $boxes = [];

        foreach ($data as $item) {
            if (is_array($item)) {
                /** @var array<string, mixed> $item */
                $boxes[] = BoxDto::fromArray($item);
            }
        }

        return $boxes;
    }

    /**
     * Информация о конкретном боксе (`box/show`).
     */
    public function show(string $boxName): BoxDto
    {
        $data = $this->client->post('box/show', [
            'box_name' => $boxName,
        ]);

        return BoxDto::fromArray($data);
    }

    /**
     * Создание нового бокса (`box/add`).
     *
     * @param  array{
     *     service: string,
     *     distributive?: string,
     *     arch?: string,
     *     backup_name?: string,
     *     iso_url?: string,
     *     box_desc?: string,
     *     pubkey?: string,
     *     use_vlan?: bool,
     *     scheduled?: bool
     * }  $params
     */
    public function add(array $params): AsyncTaskDto
    {
        $data = $this->client->post('box/add', $params);

        return AsyncTaskDto::fromArray($data);
    }

    /**
     * Удаление бокса (`box/delete`).
     */
    public function delete(string $boxName): AsyncTaskDto
    {
        $data = $this->client->post('box/delete', [
            'box_name' => $boxName,
        ]);

        return AsyncTaskDto::fromArray($data);
    }

    /**
     * Запуск бокса (`box/start`).
     */
    public function start(string $boxName): AsyncTaskDto
    {
        $data = $this->client->post('box/start', [
            'box_name' => $boxName,
        ]);

        return AsyncTaskDto::fromArray($data);
    }

    /**
     * Остановка бокса (`box/stop`).
     */
    public function stop(string $boxName): AsyncTaskDto
    {
        $data = $this->client->post('box/stop', [
            'box_name' => $boxName,
        ]);

        return AsyncTaskDto::fromArray($data);
    }

    /**
     * Перезапуск бокса (`box/restart`).
     */
    public function restart(string $boxName): AsyncTaskDto
    {
        $data = $this->client->post('box/restart', [
            'box_name' => $boxName,
        ]);

        return AsyncTaskDto::fromArray($data);
    }

    /**
     * Изменение услуг/тарифа или смена root-пароля бокса (`box/modify`).
     */
    public function modify(
        string $boxName,
        ?string $service = null,
        ?bool $rootPassword = null,
    ): AsyncTaskDto {
        $payload = ['box_name' => $boxName];

        if ($service !== null) {
            $payload['service'] = $service;
        }

        if ($rootPassword !== null) {
            $payload['root_password'] = $rootPassword;
        }

        $data = $this->client->post('box/modify', $payload);

        return AsyncTaskDto::fromArray($data);
    }

    /**
     * Переустановка ОС бокса (`box/reinstall`).
     *
     * @param  array{
     *     distributive?: string,
     *     arch?: string,
     *     backup_name?: string,
     *     pubkey?: string
     * }  $params
     */
    public function reinstall(string $boxName, array $params): AsyncTaskDto
    {
        $data = $this->client->post('box/reinstall', [
            'box_name' => $boxName,
            ...$params,
        ]);

        return AsyncTaskDto::fromArray($data);
    }

    /**
     * Восстановление бокса из бэкапа (`box/restore`).
     */
    public function restore(string $boxName, string $backupName): AsyncTaskDto
    {
        $data = $this->client->post('box/restore', [
            'box_name' => $boxName,
            'backup_name' => $backupName,
        ]);

        return AsyncTaskDto::fromArray($data);
    }

    /**
     * Включение бокса в локальную сеть (`box/local-add`).
     */
    public function addToLocalNetwork(string $boxName): AsyncTaskDto
    {
        $data = $this->client->post('box/local-add', [
            'box_name' => $boxName,
        ]);

        return AsyncTaskDto::fromArray($data);
    }

    /**
     * Отключение бокса от локальной сети (`box/local-delete`).
     */
    public function removeFromLocalNetwork(string $boxName): AsyncTaskDto
    {
        $data = $this->client->post('box/local-delete', [
            'box_name' => $boxName,
        ]);

        return AsyncTaskDto::fromArray($data);
    }
}
