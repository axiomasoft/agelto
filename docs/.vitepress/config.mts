import { defineConfig } from 'vitepress';

export default defineConfig({
    base: '/documentation/',
    cleanUrls: true,
    outDir: process.env.DOCUMENTATION_OUTPUT_DIR ?? '.vitepress/dist',
    rewrites: {
        'ideas/_index.md': 'ideas/index.md',
        'managers/_index.md': 'managers/index.md',
        'workflow/_index.md': 'workflow/index.md',
        'dev/_index.md': 'dev/index.md',
        'dev/runbooks/_index.md': 'dev/runbooks/index.md',
        'operators/_index.md': 'operators/index.md',
        'operators/production/_index.md': 'operators/production/index.md',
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
                        { text: 'Обзор в схемах', link: '/dev/architecture-overview' },
                        { text: 'Архитектура', link: '/dev/architecture' },
                        { text: 'Процессы в схемах', link: '/dev/processes' },
                        { text: 'Надёжность и отказы', link: '/dev/reliability' },
                        { text: 'Конфигурация', link: '/dev/configuration' },
                        { text: 'Команды разработки', link: '/dev/commands' },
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
