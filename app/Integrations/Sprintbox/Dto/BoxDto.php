<?php

declare(strict_types=1);

namespace App\Integrations\Sprintbox\Dto;

readonly class BoxDto
{
    /**
     * @param  list<string>  $ipv4
     * @param  list<string>  $ipv6
     * @param  list<BoxServiceDto>  $services
     * @param  list<mixed>  $backups
     * @param  list<mixed>  $snapshots
     * @param  array<string, mixed>  $raw
     */
    public function __construct(
        public string $name,
        public string $description,
        public string $distributive,
        public string $arch,
        public int $cpuCount,
        public int $memoryMb,
        public int $hddQuotaMb,
        public int $hddUsedMb,
        public int $stateId,
        public string $stateDescription,
        public array $ipv4,
        public array $ipv6,
        public ?string $vncIp,
        public ?int $vncPort,
        public ?string $vncPassword,
        public bool $useVlan,
        public array $services,
        public array $backups,
        public array $snapshots,
        public array $raw = [],
    ) {}

    public function primaryIpv4(): ?string
    {
        return $this->ipv4[0] ?? null;
    }

    public function isRunning(): bool
    {
        return $this->stateDescription === 'running' || $this->stateId === 1;
    }

    /**
     * @param  array<string, mixed>  $data
     */
    public static function fromArray(array $data): self
    {
        $ipv4 = [];
        if (isset($data['ipv4']) && is_array($data['ipv4'])) {
            foreach ($data['ipv4'] as $ip) {
                if (is_string($ip) && $ip !== '') {
                    $ipv4[] = $ip;
                }
            }
        }

        $ipv6 = [];
        if (isset($data['ipv6']) && is_array($data['ipv6'])) {
            foreach ($data['ipv6'] as $ip) {
                if (is_string($ip) && $ip !== '') {
                    $ipv6[] = $ip;
                }
            }
        }

        $services = [];
        if (isset($data['services']) && is_array($data['services'])) {
            foreach ($data['services'] as $service) {
                if (is_array($service)) {
                    /** @var array<string, mixed> $service */
                    $services[] = BoxServiceDto::fromArray($service);
                }
            }
        }

        return new self(
            name: DtoCast::str($data['name'] ?? null),
            description: DtoCast::str($data['description'] ?? null),
            distributive: DtoCast::str($data['distributive'] ?? null),
            arch: DtoCast::str($data['arch'] ?? null),
            cpuCount: DtoCast::int($data['cpu_count'] ?? null),
            memoryMb: DtoCast::int($data['memory'] ?? null),
            hddQuotaMb: DtoCast::int($data['hdd_quota'] ?? null),
            hddUsedMb: DtoCast::int($data['hdd_used'] ?? null),
            stateId: DtoCast::int($data['state_id'] ?? null),
            stateDescription: DtoCast::str($data['state_description'] ?? null),
            ipv4: $ipv4,
            ipv6: $ipv6,
            vncIp: isset($data['vnc_ip']) && is_string($data['vnc_ip']) ? $data['vnc_ip'] : null,
            vncPort: isset($data['vnc_port']) && is_numeric($data['vnc_port']) ? (int) $data['vnc_port'] : null,
            vncPassword: isset($data['vnc_password']) && is_string($data['vnc_password']) ? $data['vnc_password'] : null,
            useVlan: (bool) ($data['use_vlan'] ?? false),
            services: $services,
            backups: isset($data['backups']) && is_array($data['backups']) ? array_values($data['backups']) : [],
            snapshots: isset($data['snapshots']) && is_array($data['snapshots']) ? array_values($data['snapshots']) : [],
            raw: $data,
        );
    }
}
