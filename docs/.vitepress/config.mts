import { renderMermaidSVG } from 'beautiful-mermaid';
import { defineConfig } from 'vitepress';

export default defineConfig({
    base: '/documentation/',
    cleanUrls: true,
    markdown: {
        config(md) {
            const fence = md.renderer.rules.fence!;
            md.renderer.rules.fence = (tokens, index, options, env, renderer) => {
                const token = tokens[index];
                if (token.info.trim() !== 'mermaid') {
                    return fence(tokens, index, options, env, renderer);
                }

                const svg = renderMermaidSVG(token.content);
                const image = Buffer.from(svg).toString('base64');
                return `<figure class="documentation-diagram"><img alt="Диаграмма процесса" src="data:image/svg+xml;base64,${image}"><details><summary>Текст схемы</summary><pre>${md.utils.escapeHtml(token.content)}</pre></details></figure>`;
            };
        },
    },
    outDir: process.env.DOCUMENTATION_OUTPUT_DIR ?? '.vitepress/dist',
    rewrites: {
        'ideas/_index.md': 'ideas/index.md',
        'managers/_index.md': 'managers/index.md',
        'workflow/_index.md': 'workflow/index.md',
        'dev/_index.md': 'dev/index.md',
        'dev/runbooks/_index.md': 'dev/runbooks/index.md',
        'operators/_index.md': 'operators/index.md',
        'operators/production/_index.md': 'operators/production/index.md',
        'operators/panel/_index.md': 'operators/panel/index.md',
        'workflow/parsing/_index.md': 'workflow/parsing/index.md',
        'dev/parsing/_index.md': 'dev/parsing/index.md',
        'dev/eis/_index.md': 'dev/eis/index.md',
    },
    title: 'Agelto',
    description: 'Рабочая документация Agelto: процессы, эксплуатация и разработка',
    lang: 'ru-RU',
    themeConfig: {
        siteTitle: 'Agelto',
        nav: [
            { text: 'Главная', link: '/', activeMatch: '^/$' },
            { text: 'Для менеджеров', link: '/managers/', activeMatch: '^/managers/' },
            { text: 'Бизнес-процессы', link: '/workflow/', activeMatch: '^/workflow/' },
            { text: 'Эксплуатация', link: '/operators/', activeMatch: '^/operators/' },
            { text: 'Разработка', link: '/dev/', activeMatch: '^/dev/' },
        ],
        sidebar: {
            '/managers/': [
                {
                    text: 'Для менеджеров',
                    items: [
                        { text: 'С чего начать', link: '/managers/' },
                        { text: 'Продукт и ценность', link: '/managers/overview' },
                        { text: 'Как работает система', link: '/managers/how-it-works' },
                        { text: 'Как разбираются сметы', link: '/managers/estimate-parsing' },
                        { text: 'От файла до сметы (схемы)', link: '/workflow/parsing/' },
                        { text: 'Что есть в панели', link: '/managers/panel' },
                        { text: 'Настройки пайплайна', link: '/managers/pipeline-settings' },
                        { text: 'Надёжность', link: '/managers/reliability' },
                        { text: 'Дорожная карта', link: '/managers/roadmap' },
                    ],
                },
            ],
            '/workflow/': [
                {
                    text: 'Бизнес-процессы',
                    items: [
                        { text: 'Карта процессов', link: '/workflow/' },
                        { text: 'Сбор и поиск закупок', link: '/workflow/crawling-and-discovery' },
                        { text: 'Документы и сметы', link: '/workflow/document-and-estimate-pipeline' },
                        { text: 'Промты и качество', link: '/workflow/prompts-and-quality' },
                        { text: 'Глоссарий', link: '/workflow/glossary' },
                    ],
                },
                {
                    text: 'Разбор документов',
                    items: [
                        { text: 'От файла до сметы', link: '/workflow/parsing/' },
                        { text: 'Вызовы ИИ по типам документов', link: '/workflow/parsing/calls-per-document' },
                        { text: 'Смета как напечатано', link: '/workflow/parsing/estimate-as-printed' },
                    ],
                },
            ],
            '/operators/': [
                {
                    text: 'Начало работы',
                    items: [
                        { text: 'Для оператора', link: '/operators/' },
                        { text: 'Статусы в админке', link: '/operators/reference/statuses' },
                    ],
                },
                {
                    text: 'Руководство по админке',
                    items: [
                        { text: 'Карта меню и роли', link: '/operators/panel/' },
                        { text: 'Закупки и результаты', link: '/operators/panel/procurement' },
                        { text: 'Площадки и источники', link: '/operators/panel/platforms' },
                        { text: 'Сбор и обработка', link: '/operators/panel/collection' },
                        { text: 'ИИ: подключения, маршрутизация, инструкции, качество', link: '/operators/panel/ai-setup' },
                        { text: 'Пример: аккаунт → модель → политика', link: '/operators/panel/ai-walkthrough' },
                        { text: 'Система, прокси, документация', link: '/operators/panel/system' },
                    ],
                },
                {
                    text: 'Сервер и релизы',
                    items: [
                        { text: '1. Новый Ubuntu-сервер: полностью', link: '/operators/production/server-setup' },
                        { text: 'Полное руководство по production', link: '/operators/production/deployment' },
                        { text: 'Справочник production-команд', link: '/operators/production/commands' },
                        { text: 'Восстановление и откат', link: '/operators/production/rollback-restore' },
                        { text: 'Production troubleshooting', link: '/operators/production/troubleshooting' },
                    ],
                },
                {
                    text: 'Управление конвейером',
                    collapsed: true,
                    items: [
                        { text: 'Управление парсингом смет', link: '/operators/how-to/control-estimate-pipeline' },
                        { text: 'Настройки пайплайна', link: '/operators/how-to/change-pipeline-settings' },
                        { text: 'Каталог ИИ', link: '/operators/how-to/manage-llm-catalog' },
                        { text: 'Словари парсинга', link: '/operators/how-to/manage-parsing-dictionaries' },
                        { text: 'Проверка на эталонах', link: '/operators/how-to/verify-changes-on-golden-set' },
                        { text: 'Desktop-воркер', link: '/operators/how-to/connect-desktop-worker' },
                    ],
                },
                {
                    text: 'Работа с результатами',
                    collapsed: true,
                    items: [
                        { text: 'Проверить AI-анализ', link: '/operators/how-to/check-ai-analysis' },
                        { text: 'Ревью сметы', link: '/operators/how-to/review-estimate' },
                        { text: 'Перезапустить обработку', link: '/operators/how-to/restart-failed-run' },
                        { text: 'Необрабатываемый документ', link: '/operators/how-to/handle-unprocessable-document' },
                    ],
                },
            ],
            '/dev/': [
                {
                    text: 'Начало разработки',
                    items: [
                        { text: 'Раздел для разработчиков', link: '/dev/' },
                        { text: 'Локальный запуск', link: '/dev/getting-started' },
                        { text: 'Локальный режим нескольких площадок', link: '/dev/runbooks/local-stack' },
                        { text: 'Адаптер площадки', link: '/dev/platform-extension' },
                        { text: 'Обзор в схемах', link: '/dev/architecture-overview' },
                        { text: 'Архитектура', link: '/dev/architecture' },
                        { text: 'Процессы в схемах', link: '/dev/processes' },
                        { text: 'Надёжность и отказы', link: '/dev/reliability' },
                        { text: 'Конфигурация', link: '/dev/configuration' },
                        { text: 'Команды разработки', link: '/dev/commands' },
                    ],
                },
                {
                    text: 'Парсинг документов',
                    items: [
                        { text: 'Карта и сквозной путь', link: '/dev/parsing/' },
                        { text: 'Скрининг и поиск структуры', link: '/dev/parsing/screening-and-discovery' },
                        { text: 'Окна и склейка', link: '/dev/parsing/windows-and-stitching' },
                        { text: 'Провайдеры и кэши', link: '/dev/parsing/provider-wires' },
                        { text: 'Контекст колонок и заголовков', link: '/dev/parsing/column-context' },
                        { text: 'Сканы и чтение «глазами»', link: '/dev/parsing/scans-and-vision' },
                        { text: 'Несколько смет в PDF', link: '/dev/parsing/multi-estimate' },
                        { text: 'Форматы и архивы', link: '/dev/parsing/formats-and-archives' },
                        { text: 'Барьеры дедупликации', link: '/dev/parsing/dedup-barriers' },
                        { text: 'Слои хранения', link: '/dev/parsing/storage-layers' },
                        { text: 'Хранение документов и квитанций', link: '/dev/database' },
                        { text: 'Повторный анализ по слепку', link: '/dev/document-synthesis' },
                        { text: 'Допуск и очистка', link: '/dev/runbooks/document-retention' },
                        { text: 'Приёмка и замеры', link: '/dev/synthesis-phase4' },
                        { text: 'Запуск только с ключом API', link: '/dev/parsing/api-key-only' },
                    ],
                },
                {
                    text: 'ЕИС (zakupki.gov.ru)',
                    items: [
                        { text: 'Внутренняя кухня ЕИС', link: '/dev/eis/' },
                        { text: 'Локальная проверка ЕИС', link: '/dev/runbooks/eis-local' },
                        { text: 'Периметр: TLS, Anubis, Varnish', link: '/dev/eis/perimeter-and-anubis' },
                        { text: 'Каналы, CSV-браузер и переключатели', link: '/dev/eis/channels-and-endpoints' },
                        { text: 'Сеть, прокси и RU VDS', link: '/dev/eis/network-and-proxies' },
                        { text: 'Выбор VDS и гайд по хостерам', link: '/dev/eis/vds-providers-guide' },
                        { text: 'Браузер и Session-Broker', link: '/dev/eis/browser-and-session-broker' },
                        { text: 'Грабли и чек-лист VDS', link: '/dev/eis/pitfalls-and-runbook' },
                    ],
                },
                {
                    text: 'Система и AI',
                    items: [
                        { text: 'Краулинг', link: '/dev/crawling-pipeline' },
                        { text: 'Документы', link: '/dev/document-pipeline' },
                        { text: 'Нейросети и маршруты моделей', link: '/dev/llm-providers' },
                        { text: 'Каталог LLM и маршрут', link: '/dev/llm-catalog' },
                        { text: 'Desktop-воркер', link: '/dev/desktop-worker' },
                        { text: 'Сетевой слой и прокси', link: '/dev/network-layer' },
                        { text: 'Извлечение смет', link: '/dev/ai/estimate-extraction' },
                        { text: 'Треки разбора смет', link: '/dev/ai/estimate-tracks' },
                        { text: 'Словари парсинга', link: '/dev/ai/parsing-dictionaries' },
                        { text: 'Golden Eval Gate', link: '/dev/ai/golden-eval-gate' },
                        { text: 'Промты', link: '/dev/ai/prompts' },
                        { text: 'Настройки пайплайна', link: '/dev/runtime-settings' },
                    ],
                },
                {
                    text: 'Инфраструктура',
                    collapsed: true,
                    items: [
                        { text: 'Docker: обзор', link: '/dev/docker/' },
                        { text: 'Production-образ и runtime', link: '/dev/docker/production' },
                        { text: 'Модель релизов', link: '/dev/process/deploy' },
                        { text: 'Тестирование', link: '/dev/process/testing' },
                        { text: 'CI', link: '/dev/ci' },
                    ],
                },
            ],
        },
    },
});
