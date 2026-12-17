<?php

declare(strict_types=1);

namespace App\Services\Procurement\ControLlm\AgentHub;

use ControLlm\Errors\OperationDenied;
use ControLlm\Infrastructure\Eloquent\ExecutionTarget;

final class AgentHubDocumentOptions
{
    /** @return array<string, bool|int|string|null> */
    public static function pin(ExecutionTarget $target, string $connection, string $defaultPreset): array
    {
        // Never inherit another connection's capabilities from the shared model.
        $server = $target->capabilities_override['agenthub_server'] ?? [];
        if (! is_array($server) || ($server['connection'] ?? null) !== $connection
            || ($server['revision'] ?? null) !== $target->catalog_revision) {
            $server = [];
        }
        $version = is_string($server['api_version'] ?? null) ? $server['api_version'] : '1.0';
        $options = [
            'agenthub_api_version' => $version,
            'agenthub_catalog_revision' => $target->catalog_revision,
            'agenthub_preset' => $defaultPreset,
            'attach_reference_bundle' => config('llm.agenthub.attach_reference_bundle') === true,
        ];
        $features = $server['server_features'] ?? null;
        if (is_array($features) && in_array('job_priority', $features, true)) {
            $options['agenthub_supports_job_priority'] = true;
        }

        // Only a locally provisioned preset can opt into this external command.
        $preset = config("llm.agenthub.connections.{$connection}.estimate_validator_preset");
        if ($preset === null || $preset === '') {
            return $options;
        }
        if (! is_string($preset) || trim($preset) === '' || trim($preset) === 'structured-document-extractor') {
            throw new OperationDenied('agenthub_estimate_preset_invalid');
        }
        $validators = $server['validators'] ?? null;
        if (! preg_match('/^\d+\.\d+(?:\.\d+)?$/D', $version) || version_compare($version, '1.1', '<')
            || ! is_array($features) || ! in_array('capability_packs', $features, true)
            || ! in_array('external_validators', $features, true)
            || ! is_array($validators) || ! in_array('agelto_estimate_v3', $validators, true)) {
            throw new OperationDenied('agenthub_estimate_validator_unavailable');
        }
        $packs = $server['capability_packs'] ?? null;
        foreach (is_array($packs) ? $packs : [] as $pack) {
            if (is_array($pack) && ($pack['id'] ?? null) === 'agelto-estimates-kit'
                && ($pack['enabled'] ?? false) === true && is_string($pack['version'] ?? null) && trim($pack['version']) !== '') {
                $options['agenthub_preset'] = trim($preset);
                $options['agenthub_capability_packs'] = '["agelto-estimates-kit"]';
                $options['agenthub_pack_version'] = $pack['version'];
                $options['agenthub_validator'] = 'agelto_estimate_v3';

                return $options;
            }
        }

        throw new OperationDenied('agenthub_estimate_pack_unavailable');
    }
}
