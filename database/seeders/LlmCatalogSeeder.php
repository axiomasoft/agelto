<?php

declare(strict_types=1);

namespace Database\Seeders;

use ControLlm\Infrastructure\Eloquent\LlmModel;
use ControLlm\Infrastructure\Eloquent\LlmRoutingPolicy;
use ControLlm\Infrastructure\Eloquent\Provider;
use ControLlm\Infrastructure\Repositories\Catalog\ExecutionTargetRepository;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\DB;

/**
 * Идемпотентный сидер единого LLM-каталога (декабрь 2026: OpenAI GPT-6 + Google Gemini 4).
 * Использует firstOrCreate, чтобы никогда не перезаписывать правки оператора.
 */
final class LlmCatalogSeeder extends Seeder
{
    /**
     * Базовые провайдеры каталога.
     *
     * @var list<array<string, mixed>>
     */
    public const array PROVIDERS = [
        [
            'code' => 'openai',
            'driver' => 'openai',
            'transport_kind' => 'direct_api',
            'base_url' => 'https://api.openai.com',
            'connection_config' => [
                'api_version' => 'v1',
                'wire_protocol' => 'responses',
                'data_residency_multiplier' => '1.0',
            ],
            'is_active' => true,
        ],
        [
            'code' => 'gemini',
            'driver' => 'gemini',
            'transport_kind' => 'direct_api',
            'base_url' => 'https://generativelanguage.googleapis.com',
            'connection_config' => [
                'api_version' => 'v1',
                'wire_protocol' => 'generate_content',
                'supports_interactions_api' => true,
            ],
            'is_active' => true,
        ],
        [
            'code' => 'agenthub',
            'driver' => 'agenthub',
            'transport_kind' => 'agenthub_gateway',
            'base_url' => null,
            'connection_config' => [
                'connection_id' => 'default',
                'api_version' => 'v1',
            ],
            'is_active' => true,
        ],
    ];

    /**
     * 6 основных активных моделей + A/B-резерв gpt-6.1-sol (microUSD за 1M токенов, Standard, декабрь 2026).
     *
     * @var list<array<string, mixed>>
     */
    public const array MODELS = [
        [
            'model_key' => 'gpt-6-luna',
            'vendor' => 'openai',
            'display_name' => 'GPT-6 Luna',
            'complexity_tier' => 'triage',
            'context_window_tokens' => 1_050_000,
            'long_context_threshold_tokens' => 272_000,
            'max_output_tokens' => 128_000,
            'allowed_efforts' => ['none', 'low', 'medium', 'high', 'xhigh', 'max'],
            'default_effort' => 'none',
            'knowledge_cutoff_date' => '2026-05-18',
            'is_active' => true,
            'sort_order' => 10,
            'capabilities' => [
                'wire_protocol' => 'responses',
                'native_json_schema' => true,
                'strict_json_schema' => true,
                'raw_pdf_vision' => true,
                'files_api' => true,
                'native_excel_input' => false,
                'explicit_context_cache' => false,
                'implicit_context_cache' => false,
                'prompt_cache_breakpoints' => true,
                'prompt_cache_ttls' => ['30m', '12h'],
                'prompt_cache_min_tokens' => 1024,
                'supports_attachments' => true,
                'supports_temperature_only_when_effort_none' => true,
                'supports_temperature_with_reasoning' => false,
                'supports_batch_api' => true,
                'supports_flex_tier' => true,
                'supports_background_mode' => true,
                'supports_interactions_page_options' => false,
                'allows_free_tier_commercial' => false,
            ],
            'pricing' => [
                'schema_version' => 2,
                'currency' => 'USD',
                'input_per_1m' => 100_000,
                'cached_input_per_1m' => 10_000,
                'cache_write_30m_per_1m' => 125_000,
                'cache_write_12h_per_1m' => 250_000,
                'output_per_1m' => 500_000,
                'thinking_per_1m' => 500_000,
                'thinking_included_in_output' => true,
                'long_context_input_multiplier' => '2.0',
                'long_context_output_multiplier' => '1.5',
                'batch_multiplier' => '0.5',
                'flex_multiplier' => '0.5',
                'bg_2h_multiplier' => '0.7',
                'bg_8h_multiplier' => '0.6',
                'priority_multiplier' => '2.0',
                'cache_storage_per_1m_hour' => 0,
            ],
        ],
        [
            'model_key' => 'gpt-6.1-terra',
            'vendor' => 'openai',
            'display_name' => 'GPT-6.1 Terra',
            'complexity_tier' => 'low',
            'context_window_tokens' => 1_050_000,
            'long_context_threshold_tokens' => 272_000,
            'max_output_tokens' => 128_000,
            'allowed_efforts' => ['none', 'low', 'medium', 'high', 'xhigh', 'max'],
            'default_effort' => 'low',
            'knowledge_cutoff_date' => '2026-06-01',
            'is_active' => true,
            'sort_order' => 20,
            'capabilities' => [
                'wire_protocol' => 'responses',
                'native_json_schema' => true,
                'strict_json_schema' => true,
                'raw_pdf_vision' => true,
                'files_api' => true,
                'native_excel_input' => false,
                'explicit_context_cache' => false,
                'implicit_context_cache' => false,
                'prompt_cache_breakpoints' => true,
                'prompt_cache_ttls' => ['30m', '12h'],
                'prompt_cache_min_tokens' => 1024,
                'supports_attachments' => true,
                'supports_temperature_only_when_effort_none' => true,
                'supports_temperature_with_reasoning' => false,
                'supports_batch_api' => true,
                'supports_flex_tier' => true,
                'supports_background_mode' => true,
                'supports_interactions_page_options' => false,
                'allows_free_tier_commercial' => false,
            ],
            'pricing' => [
                'schema_version' => 2,
                'currency' => 'USD',
                'input_per_1m' => 1_000_000,
                'cached_input_per_1m' => 50_000,
                'cache_write_30m_per_1m' => 1_250_000,
                'cache_write_12h_per_1m' => 2_500_000,
                'output_per_1m' => 5_000_000,
                'thinking_per_1m' => 5_000_000,
                'thinking_included_in_output' => true,
                'long_context_input_multiplier' => '2.0',
                'long_context_output_multiplier' => '1.5',
                'batch_multiplier' => '0.5',
                'flex_multiplier' => '0.5',
                'bg_2h_multiplier' => '0.7',
                'bg_8h_multiplier' => '0.6',
                'priority_multiplier' => '2.0',
                'cache_storage_per_1m_hour' => 0,
            ],
        ],
        [
            'model_key' => 'gemini-4-hydrogen',
            'vendor' => 'gemini',
            'display_name' => 'Gemini 4 Hydrogen',
            'complexity_tier' => 'medium',
            'context_window_tokens' => 1_048_576,
            'long_context_threshold_tokens' => null,
            'max_output_tokens' => 65_536,
            'allowed_efforts' => ['low', 'medium', 'high', 'xhigh'],
            'default_effort' => 'medium',
            'knowledge_cutoff_date' => null,
            'is_active' => true,
            'sort_order' => 30,
            'capabilities' => [
                'wire_protocol' => 'generate_content',
                'native_json_schema' => true,
                'strict_json_schema' => true,
                'raw_pdf_vision' => true,
                'files_api' => true,
                'native_excel_input' => true,
                'explicit_context_cache' => false,
                'implicit_context_cache' => true,
                'implicit_cache_min_tokens' => 4096,
                'implicit_cache_tail_recompute_tokens' => 2050,
                'prompt_cache_breakpoints' => false,
                'prompt_cache_ttls' => [],
                'prompt_cache_min_tokens' => 4096,
                'supports_attachments' => true,
                'supports_temperature_only_when_effort_none' => false,
                'supports_temperature_with_reasoning' => false,
                'supports_batch_api' => true,
                'supports_flex_tier' => true,
                'supports_background_mode' => false,
                'supports_interactions_page_options' => true,
                'allows_free_tier_commercial' => false,
            ],
            'pricing' => [
                'schema_version' => 2,
                'currency' => 'USD',
                'input_per_1m' => 1_500_000,
                'cached_input_per_1m' => 75_000,
                'cache_write_30m_per_1m' => 0,
                'cache_write_12h_per_1m' => 0,
                'output_per_1m' => 7_500_000,
                'thinking_per_1m' => 7_500_000,
                'thinking_included_in_output' => false,
                'long_context_input_multiplier' => '1.0',
                'long_context_output_multiplier' => '1.0',
                'batch_multiplier' => '0.5',
                'flex_multiplier' => '0.5',
                'bg_2h_multiplier' => null,
                'bg_8h_multiplier' => null,
                'priority_multiplier' => '1.8',
                'cache_storage_per_1m_hour' => 0,
            ],
        ],
        [
            'model_key' => 'grok-4.7',
            'vendor' => 'grok',
            'display_name' => 'Grok 4.7',
            'complexity_tier' => 'high',
            'context_window_tokens' => 256_000,
            'long_context_threshold_tokens' => null,
            'max_output_tokens' => 32_768,
            'allowed_efforts' => ['low', 'medium', 'high'],
            'default_effort' => 'medium',
            'knowledge_cutoff_date' => null,
            'is_active' => true,
            'sort_order' => 35,
            'capabilities' => [
                'wire_protocol' => 'agenthub_cli',
                'native_json_schema' => true,
                'strict_json_schema' => false,
                'raw_pdf_vision' => false,
                'files_api' => false,
                'native_excel_input' => false,
                'explicit_context_cache' => false,
                'implicit_context_cache' => false,
                'prompt_cache_breakpoints' => false,
                'prompt_cache_ttls' => [],
                'prompt_cache_min_tokens' => 0,
                'supports_attachments' => true,
                'supports_temperature_only_when_effort_none' => false,
                'supports_temperature_with_reasoning' => false,
                'supports_batch_api' => false,
                'supports_flex_tier' => false,
                'supports_background_mode' => false,
                'supports_interactions_page_options' => false,
                'allows_free_tier_commercial' => false,
            ],
            'pricing' => [
                'schema_version' => 2,
                'currency' => 'USD',
                'input_per_1m' => 0,
                'cached_input_per_1m' => 0,
                'cache_write_30m_per_1m' => 0,
                'cache_write_12h_per_1m' => 0,
                'output_per_1m' => 0,
                'thinking_per_1m' => 0,
                'thinking_included_in_output' => false,
                'long_context_input_multiplier' => '1.0',
                'long_context_output_multiplier' => '1.0',
                'batch_multiplier' => null,
                'flex_multiplier' => null,
                'bg_2h_multiplier' => null,
                'bg_8h_multiplier' => null,
                'priority_multiplier' => null,
                'cache_storage_per_1m_hour' => 0,
            ],
        ],
        [
            'model_key' => 'gpt-6.2-sol',
            'vendor' => 'openai',
            'display_name' => 'GPT-6.2 Sol',
            'complexity_tier' => 'medium',
            'context_window_tokens' => 1_050_000,
            'long_context_threshold_tokens' => 272_000,
            'max_output_tokens' => 128_000,
            'allowed_efforts' => ['low', 'medium', 'high', 'xhigh', 'max'],
            'default_effort' => 'medium',
            'knowledge_cutoff_date' => '2026-06-01',
            'is_active' => true,
            'sort_order' => 40,
            'capabilities' => [
                'wire_protocol' => 'responses',
                'native_json_schema' => true,
                'strict_json_schema' => true,
                'raw_pdf_vision' => true,
                'files_api' => true,
                'native_excel_input' => false,
                'explicit_context_cache' => false,
                'implicit_context_cache' => false,
                'prompt_cache_breakpoints' => true,
                'prompt_cache_ttls' => ['30m', '12h'],
                'prompt_cache_min_tokens' => 1024,
                'supports_attachments' => true,
                'supports_temperature_only_when_effort_none' => false,
                'supports_temperature_with_reasoning' => false,
                'supports_batch_api' => true,
                'supports_flex_tier' => false,
                'supports_background_mode' => true,
                'supports_interactions_page_options' => false,
                'allows_free_tier_commercial' => false,
            ],
            'pricing' => [
                'schema_version' => 2,
                'currency' => 'USD',
                'input_per_1m' => 2_000_000,
                'cached_input_per_1m' => 100_000,
                'cache_write_30m_per_1m' => 2_500_000,
                'cache_write_12h_per_1m' => 5_000_000,
                'output_per_1m' => 10_000_000,
                'thinking_per_1m' => 10_000_000,
                'thinking_included_in_output' => true,
                'long_context_input_multiplier' => '2.0',
                'long_context_output_multiplier' => '1.5',
                'batch_multiplier' => '0.5',
                'flex_multiplier' => null,
                'bg_2h_multiplier' => '0.7',
                'bg_8h_multiplier' => '0.6',
                'priority_multiplier' => '2.0',
                'cache_storage_per_1m_hour' => 0,
            ],
        ],
        [
            'model_key' => 'gpt-6.1-sol',
            'vendor' => 'openai',
            'display_name' => 'GPT-6.1 Sol (A/B Reserve)',
            'complexity_tier' => 'medium',
            'context_window_tokens' => 1_050_000,
            'long_context_threshold_tokens' => 272_000,
            'max_output_tokens' => 128_000,
            'allowed_efforts' => ['low', 'medium', 'high', 'xhigh', 'max'],
            'default_effort' => 'medium',
            'knowledge_cutoff_date' => '2026-04-30',
            'is_active' => true,
            'sort_order' => 45,
            'capabilities' => [
                'wire_protocol' => 'responses',
                'native_json_schema' => true,
                'strict_json_schema' => true,
                'raw_pdf_vision' => true,
                'files_api' => true,
                'native_excel_input' => false,
                'explicit_context_cache' => false,
                'implicit_context_cache' => false,
                'prompt_cache_breakpoints' => true,
                'prompt_cache_ttls' => ['30m', '12h'],
                'prompt_cache_min_tokens' => 1024,
                'supports_attachments' => true,
                'supports_temperature_only_when_effort_none' => false,
                'supports_temperature_with_reasoning' => false,
                'supports_batch_api' => true,
                'supports_flex_tier' => true,
                'supports_background_mode' => false,
                'supports_interactions_page_options' => false,
                'allows_free_tier_commercial' => false,
            ],
            'pricing' => [
                'schema_version' => 2,
                'currency' => 'USD',
                'input_per_1m' => 2_000_000,
                'cached_input_per_1m' => 100_000,
                'cache_write_30m_per_1m' => 2_500_000,
                'cache_write_12h_per_1m' => 5_000_000,
                'output_per_1m' => 10_000_000,
                'thinking_per_1m' => 10_000_000,
                'thinking_included_in_output' => true,
                'long_context_input_multiplier' => '2.0',
                'long_context_output_multiplier' => '1.5',
                'batch_multiplier' => '0.5',
                'flex_multiplier' => '0.5',
                'bg_2h_multiplier' => null,
                'bg_8h_multiplier' => null,
                'priority_multiplier' => '2.0',
                'cache_storage_per_1m_hour' => 0,
            ],
        ],
        [
            'model_key' => 'gemini-4-neon',
            'vendor' => 'gemini',
            'display_name' => 'Gemini 4 Neon',
            'complexity_tier' => 'high',
            'context_window_tokens' => 1_048_576,
            'long_context_threshold_tokens' => null,
            'max_output_tokens' => 65_536,
            'allowed_efforts' => ['low', 'medium', 'high', 'xhigh'],
            'default_effort' => 'high',
            'knowledge_cutoff_date' => null,
            'is_active' => true,
            'sort_order' => 50,
            'capabilities' => [
                'wire_protocol' => 'generate_content',
                'native_json_schema' => true,
                'strict_json_schema' => true,
                'raw_pdf_vision' => true,
                'files_api' => true,
                'native_excel_input' => true,
                'explicit_context_cache' => false,
                'implicit_context_cache' => true,
                'implicit_cache_min_tokens' => 4096,
                'implicit_cache_tail_recompute_tokens' => 2050,
                'prompt_cache_breakpoints' => false,
                'prompt_cache_ttls' => [],
                'prompt_cache_min_tokens' => 4096,
                'supports_attachments' => true,
                'supports_temperature_only_when_effort_none' => false,
                'supports_temperature_with_reasoning' => false,
                'supports_batch_api' => true,
                'supports_flex_tier' => true,
                'supports_background_mode' => false,
                'supports_interactions_page_options' => true,
                'allows_free_tier_commercial' => false,
            ],
            'pricing' => [
                'schema_version' => 2,
                'currency' => 'USD',
                'input_per_1m' => 3_000_000,
                'cached_input_per_1m' => 150_000,
                'cache_write_30m_per_1m' => 0,
                'cache_write_12h_per_1m' => 0,
                'output_per_1m' => 15_000_000,
                'thinking_per_1m' => 15_000_000,
                'thinking_included_in_output' => false,
                'long_context_input_multiplier' => '1.0',
                'long_context_output_multiplier' => '1.0',
                'batch_multiplier' => '0.5',
                'flex_multiplier' => '0.5',
                'bg_2h_multiplier' => null,
                'bg_8h_multiplier' => null,
                'priority_multiplier' => '1.8',
                'cache_storage_per_1m_hour' => 0,
            ],
        ],
        [
            'model_key' => 'gpt-6.2-astra',
            'vendor' => 'openai',
            'display_name' => 'GPT-6.2 Astra',
            'complexity_tier' => 'high',
            'context_window_tokens' => 1_050_000,
            'long_context_threshold_tokens' => 272_000,
            'max_output_tokens' => 128_000,
            'allowed_efforts' => ['low', 'medium', 'high', 'xhigh', 'max'],
            'default_effort' => 'high',
            'knowledge_cutoff_date' => '2026-05-18',
            'is_active' => true,
            'sort_order' => 60,
            'capabilities' => [
                'wire_protocol' => 'responses',
                'native_json_schema' => true,
                'strict_json_schema' => true,
                'raw_pdf_vision' => true,
                'files_api' => true,
                'native_excel_input' => false,
                'explicit_context_cache' => false,
                'implicit_context_cache' => false,
                'prompt_cache_breakpoints' => true,
                'prompt_cache_ttls' => ['30m', '12h'],
                'prompt_cache_min_tokens' => 1024,
                'supports_attachments' => true,
                'supports_temperature_only_when_effort_none' => false,
                'supports_temperature_with_reasoning' => false,
                'supports_batch_api' => true,
                'supports_flex_tier' => false,
                'supports_background_mode' => true,
                'supports_interactions_page_options' => false,
                'allows_free_tier_commercial' => false,
            ],
            'pricing' => [
                'schema_version' => 2,
                'currency' => 'USD',
                'input_per_1m' => 8_000_000,
                'cached_input_per_1m' => 400_000,
                'cache_write_30m_per_1m' => 10_000_000,
                'cache_write_12h_per_1m' => 20_000_000,
                'output_per_1m' => 40_000_000,
                'thinking_per_1m' => 40_000_000,
                'thinking_included_in_output' => true,
                'long_context_input_multiplier' => '2.0',
                'long_context_output_multiplier' => '1.5',
                'batch_multiplier' => '0.5',
                'flex_multiplier' => null,
                'bg_2h_multiplier' => '0.7',
                'bg_8h_multiplier' => '0.6',
                'priority_multiplier' => '2.0',
                'cache_storage_per_1m_hour' => 0,
            ],
        ],
    ];

    /**
     * Стартовая матрица из 24 политик маршрутизации (R1).
     *
     * @var list<array<string, mixed>>
     */
    public const array ROUTING_POLICIES = [
        // screening (triage)
        ['document_type' => 'any', 'purpose' => 'screening', 'complexity_tier' => 'triage', 'priority' => 0, 'model_key' => 'gpt-6-luna', 'preferred_execution_via' => 'direct_api', 'input_mode' => 'windowed_structured', 'effort' => 'none', 'max_output_tokens' => 2048, 'min_pages' => null, 'max_pages' => null, 'max_cost_usd_micros' => null],
        ['document_type' => 'any', 'purpose' => 'screening', 'complexity_tier' => 'triage', 'priority' => 1, 'model_key' => 'gemini-4-hydrogen', 'preferred_execution_via' => 'direct_api', 'input_mode' => 'windowed_structured', 'effort' => 'low', 'max_output_tokens' => 65536, 'min_pages' => null, 'max_pages' => null, 'max_cost_usd_micros' => null],
        ['document_type' => 'any', 'purpose' => 'screening', 'complexity_tier' => 'triage', 'priority' => 2, 'model_key' => 'gemini-4-hydrogen', 'preferred_execution_via' => 'agenthub_cli', 'input_mode' => 'windowed_structured', 'effort' => 'low', 'max_output_tokens' => null, 'min_pages' => null, 'max_pages' => null, 'max_cost_usd_micros' => null],

        // column_mapper (low)
        ['document_type' => 'estimate', 'purpose' => 'column_mapper', 'complexity_tier' => 'low', 'priority' => 0, 'model_key' => 'gpt-6-luna', 'preferred_execution_via' => 'direct_api', 'input_mode' => 'hybrid_mapper', 'effort' => 'none', 'max_output_tokens' => 4096, 'min_pages' => null, 'max_pages' => null, 'max_cost_usd_micros' => null],
        ['document_type' => 'estimate', 'purpose' => 'column_mapper', 'complexity_tier' => 'low', 'priority' => 1, 'model_key' => 'gpt-6.1-terra', 'preferred_execution_via' => 'direct_api', 'input_mode' => 'hybrid_mapper', 'effort' => 'none', 'max_output_tokens' => 4096, 'min_pages' => null, 'max_pages' => null, 'max_cost_usd_micros' => null],

        // discovery (any)
        ['document_type' => 'estimate', 'purpose' => 'discovery', 'complexity_tier' => 'any', 'priority' => 0, 'model_key' => 'gpt-6-luna', 'preferred_execution_via' => 'direct_api', 'input_mode' => 'windowed_structured', 'effort' => 'none', 'max_output_tokens' => 4096, 'min_pages' => null, 'max_pages' => null, 'max_cost_usd_micros' => null],
        ['document_type' => 'estimate', 'purpose' => 'discovery', 'complexity_tier' => 'any', 'priority' => 1, 'model_key' => 'gemini-4-hydrogen', 'preferred_execution_via' => 'direct_api', 'input_mode' => 'whole_pdf_interactions', 'effort' => 'low', 'max_output_tokens' => 65536, 'min_pages' => null, 'max_pages' => null, 'max_cost_usd_micros' => null],

        // extraction (low)
        ['document_type' => 'estimate', 'purpose' => 'extraction', 'complexity_tier' => 'low', 'priority' => 0, 'model_key' => 'gemini-4-hydrogen', 'preferred_execution_via' => 'agenthub_cli', 'input_mode' => 'attached_document_dialogue', 'effort' => 'low', 'max_output_tokens' => null, 'min_pages' => null, 'max_pages' => null, 'max_cost_usd_micros' => null],
        ['document_type' => 'estimate', 'purpose' => 'extraction', 'complexity_tier' => 'low', 'priority' => 1, 'model_key' => 'gpt-6.1-terra', 'preferred_execution_via' => 'agenthub_cli', 'input_mode' => 'attached_document_dialogue', 'effort' => 'low', 'max_output_tokens' => null, 'min_pages' => null, 'max_pages' => null, 'max_cost_usd_micros' => null],
        ['document_type' => 'estimate', 'purpose' => 'extraction', 'complexity_tier' => 'low', 'priority' => 2, 'model_key' => 'gpt-6.1-terra', 'preferred_execution_via' => 'direct_api', 'input_mode' => 'windowed_structured', 'effort' => 'low', 'max_output_tokens' => 16384, 'min_pages' => null, 'max_pages' => null, 'max_cost_usd_micros' => null],
        ['document_type' => 'estimate', 'purpose' => 'extraction', 'complexity_tier' => 'low', 'priority' => 3, 'model_key' => 'gemini-4-hydrogen', 'preferred_execution_via' => 'direct_api', 'input_mode' => 'whole_pdf_interactions', 'effort' => 'low', 'max_output_tokens' => 65536, 'min_pages' => null, 'max_pages' => null, 'max_cost_usd_micros' => null],

        // extraction (medium)
        ['document_type' => 'estimate', 'purpose' => 'extraction', 'complexity_tier' => 'medium', 'priority' => 0, 'model_key' => 'gemini-4-hydrogen', 'preferred_execution_via' => 'agenthub_cli', 'input_mode' => 'attached_document_dialogue', 'effort' => 'medium', 'max_output_tokens' => null, 'min_pages' => null, 'max_pages' => null, 'max_cost_usd_micros' => null],
        ['document_type' => 'estimate', 'purpose' => 'extraction', 'complexity_tier' => 'medium', 'priority' => 1, 'model_key' => 'gpt-6.1-terra', 'preferred_execution_via' => 'agenthub_cli', 'input_mode' => 'attached_document_dialogue', 'effort' => 'low', 'max_output_tokens' => null, 'min_pages' => null, 'max_pages' => null, 'max_cost_usd_micros' => null],
        ['document_type' => 'estimate', 'purpose' => 'extraction', 'complexity_tier' => 'medium', 'priority' => 2, 'model_key' => 'gpt-6.1-terra', 'preferred_execution_via' => 'direct_api', 'input_mode' => 'windowed_structured', 'effort' => 'low', 'max_output_tokens' => 16384, 'min_pages' => 1, 'max_pages' => 75, 'max_cost_usd_micros' => null],
        ['document_type' => 'estimate', 'purpose' => 'extraction', 'complexity_tier' => 'medium', 'priority' => 3, 'model_key' => 'gemini-4-hydrogen', 'preferred_execution_via' => 'direct_api', 'input_mode' => 'whole_pdf_interactions', 'effort' => 'medium', 'max_output_tokens' => 65536, 'min_pages' => null, 'max_pages' => null, 'max_cost_usd_micros' => null],
        ['document_type' => 'estimate', 'purpose' => 'extraction', 'complexity_tier' => 'medium', 'priority' => 4, 'model_key' => 'gpt-6.2-sol', 'preferred_execution_via' => 'direct_api', 'input_mode' => 'windowed_structured', 'effort' => 'medium', 'max_output_tokens' => 32768, 'min_pages' => null, 'max_pages' => null, 'max_cost_usd_micros' => null],

        // extraction (high)
        ['document_type' => 'estimate', 'purpose' => 'extraction', 'complexity_tier' => 'high', 'priority' => 0, 'model_key' => 'gemini-4-neon', 'preferred_execution_via' => 'agenthub_cli', 'input_mode' => 'attached_document_dialogue', 'effort' => 'high', 'max_output_tokens' => null, 'min_pages' => null, 'max_pages' => null, 'max_cost_usd_micros' => null],
        ['document_type' => 'estimate', 'purpose' => 'extraction', 'complexity_tier' => 'high', 'priority' => 1, 'model_key' => 'gpt-6.2-sol', 'preferred_execution_via' => 'agenthub_cli', 'input_mode' => 'attached_document_dialogue', 'effort' => 'high', 'max_output_tokens' => null, 'min_pages' => null, 'max_pages' => null, 'max_cost_usd_micros' => null],
        ['document_type' => 'estimate', 'purpose' => 'extraction', 'complexity_tier' => 'high', 'priority' => 2, 'model_key' => 'gemini-4-neon', 'preferred_execution_via' => 'direct_api', 'input_mode' => 'whole_pdf_interactions', 'effort' => 'medium', 'max_output_tokens' => 65536, 'min_pages' => null, 'max_pages' => null, 'max_cost_usd_micros' => null],
        ['document_type' => 'estimate', 'purpose' => 'extraction', 'complexity_tier' => 'high', 'priority' => 3, 'model_key' => 'gpt-6.2-sol', 'preferred_execution_via' => 'direct_api', 'input_mode' => 'windowed_structured', 'effort' => 'medium', 'max_output_tokens' => 32768, 'min_pages' => null, 'max_pages' => null, 'max_cost_usd_micros' => null],
        ['document_type' => 'estimate', 'purpose' => 'extraction', 'complexity_tier' => 'high', 'priority' => 4, 'model_key' => 'gpt-6.2-astra', 'preferred_execution_via' => 'agenthub_cli', 'input_mode' => 'attached_document_dialogue', 'effort' => 'high', 'max_output_tokens' => null, 'min_pages' => null, 'max_pages' => null, 'max_cost_usd_micros' => null],

        // repair (any)
        ['document_type' => 'estimate', 'purpose' => 'repair', 'complexity_tier' => 'any', 'priority' => 0, 'model_key' => 'gemini-4-neon', 'preferred_execution_via' => 'direct_api', 'input_mode' => 'whole_pdf_interactions', 'effort' => 'medium', 'max_output_tokens' => 65536, 'min_pages' => null, 'max_pages' => null, 'max_cost_usd_micros' => null],
        ['document_type' => 'estimate', 'purpose' => 'repair', 'complexity_tier' => 'any', 'priority' => 1, 'model_key' => 'gpt-6.2-sol', 'preferred_execution_via' => 'direct_api', 'input_mode' => 'windowed_structured', 'effort' => 'medium', 'max_output_tokens' => 32768, 'min_pages' => null, 'max_pages' => null, 'max_cost_usd_micros' => null],
        ['document_type' => 'estimate', 'purpose' => 'repair', 'complexity_tier' => 'any', 'priority' => 2, 'model_key' => 'gpt-6.2-astra', 'preferred_execution_via' => 'direct_api', 'input_mode' => 'windowed_structured', 'effort' => 'high', 'max_output_tokens' => 32768, 'min_pages' => 1, 'max_pages' => 5, 'max_cost_usd_micros' => 1_500_000],
    ];

    public function run(): void
    {
        DB::transaction(function (): void {
            foreach (self::PROVIDERS as $provider) {
                Provider::query()->firstOrCreate(
                    ['code' => $provider['code']],
                    [
                        'driver' => $provider['driver'],
                        'transport_kind' => $provider['transport_kind'],
                        'base_url' => $provider['base_url'],
                        'connection_config' => $provider['connection_config'],
                        'is_active' => $provider['is_active'],
                    ],
                );
            }

            $modelIdsByKey = [];
            foreach (self::MODELS as $model) {
                $record = LlmModel::query()->firstOrCreate(
                    ['model_key' => $model['model_key']],
                    [
                        'vendor' => $model['vendor'],
                        'display_name' => $model['display_name'],
                        'complexity_tier' => $model['complexity_tier'],
                        'context_window_tokens' => $model['context_window_tokens'],
                        'long_context_threshold_tokens' => $model['long_context_threshold_tokens'],
                        'max_output_tokens' => $model['max_output_tokens'],
                        'allowed_efforts' => $model['allowed_efforts'],
                        'default_effort' => $model['default_effort'],
                        'capabilities' => $model['capabilities'],
                        'pricing' => $model['pricing'],
                        'knowledge_cutoff_date' => $model['knowledge_cutoff_date'],
                        'eol_date' => null,
                        'successor_model_key' => null,
                        'is_active' => $model['is_active'],
                        'sort_order' => $model['sort_order'],
                    ],
                );
                $modelKey = is_string($model['model_key']) ? $model['model_key'] : '';
                $modelIdsByKey[$modelKey] = $record->id;
            }

            foreach (self::ROUTING_POLICIES as $policy) {
                $criteria = array_filter([
                    'min_pages' => $policy['min_pages'],
                    'max_pages' => $policy['max_pages'],
                    'requires_raw_pdf_vision' => false,
                ], static fn (mixed $value): bool => $value !== null);

                LlmRoutingPolicy::query()->firstOrCreate(
                    [
                        'scope_key' => $policy['document_type'],
                        'purpose' => $policy['purpose'],
                        'complexity_tier' => $policy['complexity_tier'],
                        'model_id' => $modelIdsByKey[$policy['model_key']],
                        'preferred_execution_via' => $policy['preferred_execution_via'],
                    ],
                    [
                        'priority' => $policy['priority'],
                        'pinned_account_id' => null,
                        'input_mode' => $policy['input_mode'],
                        'service_tier' => 'standard',
                        'effort' => $policy['effort'],
                        'max_output_tokens' => $policy['max_output_tokens'],
                        'max_cost_usd_micros' => $policy['max_cost_usd_micros'],
                        'criteria' => $criteria,
                        'criteria_schema_version' => 1,
                        'is_active' => true,
                    ],
                );
            }

            $connections = config('llm.agenthub.connections', []);
            if (is_array($connections)) {
                foreach ($connections as $connection) {
                    $budgetAccount = is_array($connection) ? ($connection['budget_account'] ?? null) : null;
                    if (! is_string($budgetAccount) || trim($budgetAccount) === '') {
                        continue;
                    }
                    DB::statement(
                        'INSERT INTO llm_budget_accounts (account_id, currency, unknown_count_threshold, policy_actor, policy_reason)
                         VALUES (?, ?, ?, ?, ?)
                         ON CONFLICT (account_id) DO NOTHING',
                        [trim($budgetAccount), 'USD', 1, 'seeder:llm_catalog', 'agenthub_default_budget_account'],
                    );
                }
            }
        });

        // Accounts added before a reseed get routes to newly seeded models.
        app(ExecutionTargetRepository::class)->provisionDirectApi();
    }
}
