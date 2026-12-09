<?php

declare(strict_types=1);

namespace App\Integrations\Sprintbox\Resources;

use App\Integrations\Sprintbox\Dto\AsyncTaskDto;
use App\Integrations\Sprintbox\Dto\BackupDto;
use App\Integrations\Sprintbox\Dto\ScheduledBackupDto;
use App\Integrations\Sprintbox\SprintboxClient;

readonly class BackupsResource
{
    public function __construct(
        private SprintboxClient $client,
    ) {}

    /**
     * Список всех бэкапов на аккаунте (`backups/list`).
     *
     * @return list<BackupDto>
     */
    public function list(): array
    {
        $data = $this->client->post('backups/list');
        $backups = [];

        foreach ($data as $item) {
            if (is_array($item)) {
                /** @var array<string, mixed> $item */
                $backups[] = BackupDto::fromArray($item);
            }
        }

        return $backups;
    }

    /**
     * Информация о бэкапах бокса (`backup/show`).
     *
     * @return list<BackupDto>
     */
    public function show(string $boxName): array
    {
        $data = $this->client->post('backup/show', [
            'box_name' => $boxName,
        ]);

        if (isset($data['name']) || isset($data['backup_name'])) {
            return [BackupDto::fromArray($data)];
        }

        $backups = [];
        foreach ($data as $item) {
            if (is_array($item)) {
                /** @var array<string, mixed> $item */
                $backups[] = BackupDto::fromArray($item);
            }
        }

        return $backups;
    }

    /**
     * Создание бэкапа (`backup/add`).
     */
    public function add(string $boxName, string $description, bool $live = false): AsyncTaskDto
    {
        $data = $this->client->post('backup/add', [
            'box_name' => $boxName,
            'backup_desc' => $description,
            'live' => $live,
        ]);

        return AsyncTaskDto::fromArray($data);
    }

    /**
     * Удаление бэкапа (`backup/delete`).
     */
    public function delete(string $backupName): AsyncTaskDto
    {
        $data = $this->client->post('backup/delete', [
            'backup_name' => $backupName,
        ]);

        return AsyncTaskDto::fromArray($data);
    }

    /**
     * Список автобэкапов по расписанию (`backup/scheduled-show`).
     *
     * @param  list<string>  $boxNames
     * @return list<ScheduledBackupDto>
     */
    public function scheduledShow(array $boxNames): array
    {
        $data = $this->client->post('backup/scheduled-show', [
            'box_names' => $boxNames,
        ]);

        $items = [];
        foreach ($data as $key => $item) {
            if (is_array($item)) {
                /** @var array<string, mixed> $item */
                $items[] = ScheduledBackupDto::fromArray((string) $key, $item);
            }
        }

        return $items;
    }

    /**
     * Включение автобэкапов по расписанию (`backup/scheduled-on`).
     *
     * @return array<string, mixed>
     */
    public function scheduledOn(
        string $boxName,
        ?int $timeOfDayStart = null,
        ?int $timeOfDayEnd = null,
    ): array {
        $payload = ['box_name' => $boxName];

        if ($timeOfDayStart !== null) {
            $payload['time_of_day_start'] = $timeOfDayStart;
        }

        if ($timeOfDayEnd !== null) {
            $payload['time_of_day_end'] = $timeOfDayEnd;
        }

        return $this->client->post('backup/scheduled-on', $payload);
    }

    /**
     * Выключение автобэкапов по расписанию (`backup/scheduled-off`).
     *
     * @return array<string, mixed>
     */
    public function scheduledOff(string $boxName): array
    {
        return $this->client->post('backup/scheduled-off', [
            'box_name' => $boxName,
        ]);
    }

    /**
     * Изменение расписания автобэкапов (`backup/scheduled-modify`).
     *
     * @return array<string, mixed>
     */
    public function scheduledModify(
        string $boxName,
        ?int $timeOfDayStart = null,
        ?int $timeOfDayEnd = null,
    ): array {
        $payload = ['box_name' => $boxName];

        if ($timeOfDayStart !== null) {
            $payload['time_of_day_start'] = $timeOfDayStart;
        }

        if ($timeOfDayEnd !== null) {
            $payload['time_of_day_end'] = $timeOfDayEnd;
        }

        return $this->client->post('backup/scheduled-modify', $payload);
    }
}
