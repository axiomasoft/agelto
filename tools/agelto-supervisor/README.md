# `agelto-supervisor`

Небольшой супервизор на Rust для Agelto: PID 1 с подбором осиротевших процессов, ротация демонов без разрыва обслуживания и
внешний сторожевой контроль.

## Возможности

- **Ротация без разрыва (`1 → 2 → 1`).** Долгоживущие PHP-демоны перезапускаются по сроку работы (`max_runtime_secs` с разбросом)
  или по потолку памяти `VmRSS` (`max_rss_mb`, читается из `/proc/<pid>/status`). Новый экземпляр запускается первым, и
  только после сигнала `ready` (или после заданного времени работы) старый останавливается. Неудачный новый экземпляр
  убивается, старый остаётся, повтор откладывается на паузу.
- **Изоляция процессов.** `setpgid`, канал keepalive и `PR_SET_CHILD_SUBREAPER` не оставляют сирот, если упал супервизор или
  демон.
- **Контроль зависаний.** Демон присылает JSON-датаграммы (`ready`, `tick_start`, `tick_done`, `stopping`) через
  `AGELTO_SUPERVISOR_SOCK`; если такт длится дольше `stall_timeout_secs`, группа процессов убивается.
- **«Деградировал» не значит «упал».** Демон в состоянии `Degraded` (например, `outbox_quarantined`) не снимает `200` с
  `/readyz`, но отдаёт `agelto_supervisor_service_degraded{...} 1` в `/metrics` и `/healthz`.
- **Внешние проверки и оповещения.** HTTP-проверки, команды с JSON-ответом (`app:readiness`, `process:health-report`,
  `process:diagnostics`) и проверка диска через `statvfs`; оповещения уходят в webhook или Telegram без повторов в паузу, с
  отдельным сообщением `[RESOLVED]` при восстановлении.

## Использование

```bash
cargo test --locked
cargo build --release --locked
./target/release/agelto-supervisor validate --config supervisor.example.toml
./target/release/agelto-supervisor run --config supervisor.example.toml
./target/release/agelto-supervisor probe --url http://127.0.0.1:9191 --ready
```
