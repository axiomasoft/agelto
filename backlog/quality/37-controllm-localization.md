# 37 · Перевести формы и карточки ControLlm на русский

[P2 · Качество](README.md) · ControLlm Filament → Agelto

## Что проверено

В [закреплённой версии](../../docker/private-vendors.lock.json) ControLlm 1.2.0 есть словари `packages/filament/resources/lang/{en,ru}/controllm.php`. При этом [ProviderForm](https://github.com/axiomasoft/controllm/blob/14099b38361a5ac893e676ee19bce658750208cd/packages/filament/src/Resources/Providers/Schemas/ProviderForm.php) задаёт `Provider code`, `Driver` и `API Base URL` прямо в коде. В [PromptInfolist](https://github.com/axiomasoft/controllm/blob/14099b38361a5ac893e676ee19bce658750208cd/packages/filament/src/Resources/Prompts/Schemas/PromptInfolist.php) аналогично задано `Prompt Settings`. [Руководство оператора](../../docs/operators/panel/ai-setup.md) уже использует русские термины.

[Сценарий оператора](../../e2e/operator-workflow.spec.ts) ищет английские названия полей. [Проверка адаптивности](../../e2e/admin-navigation-responsive.spec.ts) ожидает `Prompt Settings`, `Prompt Content`, `Version History` на действующем пути `/admin/ai/prompts`.

## Что сделать

1. В ControLlm составить перечень видимых строк форм, карточек, секций, подсказок, действий и ошибок валидации. Проверить провайдеров, модели, аккаунты, цели исполнения, политики маршрутизации и инструкции. Отдельно отметить уже переведённые подписи.
2. Добавить недостающие ключи в существующие словари обеих локалей и использовать принятый пакетный вызов `__('controllm::controllm.…')`. Согласовать терминологию с руководством. Коды провайдеров, идентификаторы моделей, URL, имена полей и значения, передаваемые в API, оставить без изменений.
3. В пакете проверить полноту пар ключей, подстановки переменных и отображение форм в обеих локалях. Зафиксировать совместимую версию. В Agelto обновить зависимости и проверить действующие подписи до изменения селекторов.
4. Перевести селекторы Playwright на русские доступные имена. Сохранить проверку ошибочного адреса, создания подключения, повторного открытия и истории версий. Сверить руководство и отображение на узком экране.

## Приёмка

- [ ] На русской форме видны «Код провайдера», «Тип подключения», «Тип транспорта» и «Адрес API». У карточки инструкции переведены все три проверяемых раздела. В интерфейсе нет необработанных ключей.
- [ ] Английская локаль работает без русских подстановок. Ошибки валидации отображаются на выбранном языке. Значения сохраняются в прежнем формате.
- [ ] Оба сценария проходят без альтернативных селекторов на двух языках, ослабления проверок и горизонтальной прокрутки. Путь `/admin/ai/prompts` сохранён.
- [ ] Приложены версия пакета, результаты проверок словарей и примеры экранов с тестовыми данными, без ключей подключения.

## Проверка в Agelto

На изолированном стенде с настроенным тестовым интерфейсом выполнить

```bash
make core-manifest-check
make core-test-file TEST_FILE=tests/Feature/Admin/Panel/FilamentSchemaContractTest.php
make core-test-file TEST_FILE=tests/Feature/Admin/Panel/NavigationLabelsTest.php
pnpm exec playwright test e2e/operator-workflow.spec.ts e2e/admin-navigation-responsive.spec.ts
```
