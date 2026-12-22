# 01 · Типизировать истечение окна отправки и предел TTL

[P3 · Качество](README.md) · Proxyma → ControLlm → Agelto

## Что проверено

В [закреплённой версии](../../docker/private-vendors.lock.json) Proxyma 1.3.0 [AuthorizedWireRequest](https://github.com/axiomasoft/proxyma/blob/dd725b93f87268e241c20f3aab1e41509f4aceae/packages/core/src/Domain/Execution/AuthorizedWireRequest.php) вызывает обработчик позднего отказа и выбрасывает общий `LogicException` как при активации, так и при потреблении разрешения. В [QueueLimits](https://github.com/axiomasoft/proxyma/blob/dd725b93f87268e241c20f3aab1e41509f4aceae/packages/core/src/Domain/Admission/QueueLimits.php) верхняя граница `ticketTtlMs` зашита числом 60 000.

В [адаптере ControLlm](https://github.com/axiomasoft/controllm/blob/14099b38361a5ac893e676ee19bce658750208cd/packages/proxyma-bridge/src/Transport/ProxymaPreparedTransport.php) уже есть `DispatchWindowExpiredException`. [ProviderJointSendTest](../../tests/Integration/Procurement/Concurrency/ProviderJointSendTest.php) проверяет освобождение сетевого слота. Оставшаяся работа нужна, чтобы отличать истечение срока от прочих нарушений контракта и получать предел TTL из одного места.

## Что сделать

1. В Proxyma ввести совместимый с существующими обработчиками тип `DispatchWindowExpired` для двух веток истечения срока. Сохранить однократное уведомление об отказе и действующую границу времени. Ошибки идентичности запроса и повторного использования разрешения оставить различимыми.
2. Опубликовать `QueueLimits::MAX_TICKET_TTL_MS`, использовать при валидации. Проверить 0, 1, предельное значение и превышение на 1 мс. Сохранить текущее значение по умолчанию.
3. В ControLlm сопоставить новый тип с действующим внешним исключением. Не определять исход по тексту сообщения. Сохранить отдельную проверку доказательства отсутствия отправки для той же попытки.
4. После совместимых релизов обновить закреплённые версии в Agelto и согласовать [проверку таймаутов](../../tests/Unit/Config/QueueTimeoutInvariantTest.php) с публичным пределом. Сохранить независимую проверку выбранного значения конфигурации.

## Приёмка

- [ ] В Proxyma проверены обе точки истечения и успешная отправка на границе. Посторонний `LogicException` не превращается в истечение окна.
- [ ] При позднем отказе после commit сервер не получает байтов, записан `not_dispatched`, сетевой lease освобождён, `inflight` равен нулю. На проверяемом шаге финансовый резерв по-прежнему `reserved`.
- [ ] Неизвестный исход не приводит к автоматической повторной отправке. Проверки владельца после ожидания слота по-прежнему проходят.
- [ ] Приложены версии обоих пакетов и результаты их тестов плюс проверка интеграции с зафиксированными зависимостями.

## Проверка в Agelto

```bash
make core-manifest-check
make core-test-file TEST_FILE=tests/Unit/Config/QueueTimeoutInvariantTest.php
make core-test-file TEST_FILE=tests/Feature/Llm/Routing/GenerationRoutingTest.php
make core-test-file TEST_FILE=tests/Integration/Procurement/Concurrency/ProviderJointSendTest.php
```
