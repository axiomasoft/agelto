<?php

declare(strict_types=1);

namespace App\Integrations\Sprintbox\Resources;

use App\Integrations\Sprintbox\Dto\TaskStatusDto;
use App\Integrations\Sprintbox\SprintboxClient;

readonly class TasksResource
{
    public function __construct(
        private SprintboxClient $client,
    ) {}

    /**
     * Статус выполнения асинхронной задачи (`status/show`).
     */
    public function status(string $taskId): TaskStatusDto
    {
        $data = $this->client->post('status/show', [
            'id' => $taskId,
        ]);

        return TaskStatusDto::fromArray($data);
    }
}
