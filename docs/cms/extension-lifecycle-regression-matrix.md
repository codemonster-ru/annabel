# Stage 9 — итоговая матрица L01–L26

**Stage 9 CLOSED для квалифицированного локального профиля. Решение от 3 декабря 2026 г.** L01–L22 и L24–L26 — PASS в ранее принятой
локальной области Linux ARM64, PHP-FPM 8.5.13, MySQL 8.4.13/InnoDB и HTTPS.
L23 — **ACCEPTED WITH OWNER EXCEPTION**. A8/B8 SHA-256
`2b43d209cccb61b81e95cd70c2ab9b19fdbd7a3e7eda24625e061ed01a828701`. Результаты A7 перенесены
только в пределах подтверждённого совпадения байтов и путей.
[Запись приёмки](extension-lifecycle-acceptance.md).

| ID | Итог | A8 и область применимости A7 |
| --- | --- | --- |
| L01 · Exact artifact | PASS локально | Побайтовая дельта A7→A8 сохраняет admission loader, manifests, release identity и весь Runtime selection. S3 повторил exact digest и tampering. |
| L02 · Install и enable | PASS локально | Три обычных HTTPS install/enable прошли на A8. S3 повторил ownership, dependencies, disable, uninstall и reinstall. |
| L03 · Authority | PASS локально | Анонимный JSON management получил 401. Авторизованный JSON получил 200. S1 MySQL проверен на том же стенде. Разделение операторской и DDL authorities подтверждено A7. |
| L04 · Read-only preflight | PASS локально | Read-only preflight, exact source pins и fingerprint сохраняют реализацию и доказательства A7/G4. |
| L05 · Stale, ABA, replay | PASS для reference | Форматы confirmations, durable outcome и state machine совпали с A7. Evidence A7 сохраняет применимость. |
| L06 · Compatible consumer | PASS локально | Обычный update при enabled dependent отклонён S3. G4 A7 остаётся точным evidence coordinated profile. Coordinated profile ANN-006 вступил в силу в квалифицированной локальной области после принятия ANN-007 и завершения Stage 9. |
| L07 · D1 migration identity | PASS для проверенных schema-writer profiles | Native runner, Database 2.3.0 и guards побайтно совпали с A7. S3 повторил MySQL lock loss и отказ с сохранением claims. |
| L08 · D2, fresh и historical upgrade | PASS для bundled profile | A8 свежая установка вошла в exact FPM и D5 HTTPS Setup. S2 повторил восстанавливаемые границы. A7 сохраняет доказательства исторических upgrades. D2 OPEN принят владельцем. |
| L09 · Несколько процессов и releases | PASS локально | Профиль Recovery, переходы и контроль независимой SQL-сессии побайтно совпали с A7. A8 отдельно проверил закрытый writer fence для ingress и доступ к авторизованному статусу. |
| L10 · Частичная MySQL DDL | PASS локально | A8 S3 повторил pending и lock loss после DDL. Journal A7 сохраняет доказательства точного сценария B. |
| L11 · Module update и settings | PASS локально | Те же три exact pins Noticeboard, Minimal и Reader успешно активированы, четыре runtime routes и authenticated Admin отвечают 200. A7 G4 сохраняет evidence coordinated settings и revision. |
| L12 · Theme settings и versions | PASS для reference | A8 D5 переключал три exact theme fixtures через действующий authenticated Admin. Сохранение Fieldnotes settings и reconciliation остаются областью A7. |
| L13 · Enrollment и exact owners | PASS для B/D reference | Exact release/asset/registry contract и operator state machine совпали с A7. Клиентские runtime pins C и D сверены отдельно. |
| L14 · References и FAQ CAS | PASS локально | FAQ CAS, Page revision, resume и receipts побайтно совпали с A7. Доказательство A7 для трёх revisions сохраняет применимость. |
| L15 · Asset generation | PASS для reference | AssetStore и ANN-003 path совпали с A7. D4 A8 повторил один scoped catalogue на поверхность, production offline build повторно собрал 250 files. |
| L16 · Interruption / readiness | PASS для reference | Реализация checkpoints B/D и readiness осталась побайтно той же. A8 прошёл 40 base readiness и 40 structured readiness. Проверка writer fence повторена. |
| L17 · Recovery A/B/C | PASS для reference | CLI Recovery, restore checks и journal сохранены по полному archive diff. Доказательства A7/A4 относятся к тем же границам исполнения. |
| L18 · Recovery D | PASS локально | A7 сохраняет exact evidence Recovery D и S1 correlation. При закрытом fence A8 проверил авторизованные management/status routes. |
| L19 · Signed uninstall / retention | PASS для reference | A8 S3 повторил exact install/uninstall/reinstall, claims и eligibility. Signed retention применима из A7. |
| L20 · Admin / browser | PASS для автоматизированного A4 reference | A7 browser evidence применимо по идентичным frontend bytes и route definitions. A8 проверил HTTPS anonymous/authenticated, inventory и optional routes. |
| L21 · S1–S6 / UID | PASS для локального reference | A8 S1–S3, восемь Setup HTTPS requests с нулём DB/optional opens и отдельный закрытый fence. S4–S6 продолжают опираться на совпавшие A7 service boundaries. |
| L22 · ANN-001–006 / D4 / D5 | PASS для локальных функциональных контрактов | A8 D4 повторил filesystem, SQL, memory и non-interactive transfer. D5 подтвердил исходную строку 5 для трёх тем. A7 FAQ transfer применим по идентичным bytes. |
| L23 · Performance | **ACCEPTED WITH OWNER EXCEPTION** | 11 абсолютных FAIL и семь контролируемых PASS из исходных 18 FAIL. Исключение ограничено точным A8, pins, workloads и контролируемым локальным профилем. [Решение владельца и измерения](extension-lifecycle-performance-decision.md). |
| L24 · Packaging | PASS | Независимые A8/B8 совпали, exact read-only offline extraction и asset rebuild прошли. Проверены нормализованные mtimes и отсутствие Node.js в runtime. |
| L25 · Dependencies и locks | PASS | Production Composer/npm locks совпали с A7. Опубликованный Database 2.3.0 с точным source/dist подтверждён внутри собранного архива. |
| L26 · Retention и S1 | PASS для локальных правил и процедур | Retention, calendar windows, active pins, confirmation и S1 audit сохранены по точной дельте A7. Область календарного production-опыта остаётся отдельной. |

**M01 NOT TESTED.** Автоматизированные Chromium, Firefox и Playwright WebKit
относятся к локальному browser reference. Native Safari, VoiceOver, NVDA и
Windows Contrast сохраняют отдельную область квалификации.

**C01 NOT TESTED.** Коммерческий host, intended ingress и production storage
требуют отдельной квалификации.

**D1 и D2 OPEN, D4 и D5 CLOSED в принятой области.** Локальные процедуры
retention и тесты порогов с управляемым временем пройдены в квалифицированной
области. Календарная эксплуатация retention остаётся отдельной.
[Technical Debt Register](technical-debt-register.md#stage-9-lifecycle-qualification).

Источники переноса — квалификация A7, `package-delta-A7-A8.log`, историческая
`Stage-9-Regression-Matrix.ru.md`, `http-D-targeted.jsonl`,
`phpunit-D-targeted.log`, `phpunit-D-S3.log`, `l21-setup-isolation-D.log`,
`d5-A8.jsonl` и завершённая controlled campaign. Результаты этих проверок
сохраняются в исходных evidence. Новая запись отражает решение владельца.
