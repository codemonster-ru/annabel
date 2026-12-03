# ANN-007 — Extension Lifecycle Standard

**Accepted · 3 декабря 2026 г.** Владелец принял ANN-007 для квалифицированного локального профиля Stage 9. Ранее рассмотренный Draft 0.3 датирован 2 декабря 2026 г. и основан на canonical Annabel `522cf78271b7e36283048b0a345c723560cb66e1`. O1–O5 согласованы как условия реализации Stage 9. Область принятия и доказательства указаны в [записи приёмки Stage 9](extension-lifecycle-acceptance.md).

## 1. Область применения

Стандарт регулирует смену состояний локально поставленных доверенных Modules, Themes и Components, включая планирование, активацию, обновление, снятие с исполнения, удаление и восстановление. Поддерживаемый начальный профиль — один Linux host, PHP-FPM, MySQL/InnoDB, HTTPS и раздельные operator/runtime identities. Реализация MUST явно объявить проверенные версии платформ, topology, поддержанные исходные deployment pins и разрешённые переходы.

Термины **MUST** и **MUST NOT** задают обязательство и запрет. **SHOULD** требует следовать правилу либо документировать проверяемое основание отклонения. **MAY** разрешает опцию в пределах указанной authority и conformance.

Используются принятые контракты композиции, Admin, assets, themes, components и modules. ANN-007 определяет согласованный переход поверх их источников состояния. S1–S6 продолжают действовать. Отсутствие admission или подтверждённого deployment state не расширяет полномочий. Поставка, provenance, network repositories, marketplace, publisher keys, licensing, entitlements, automatic updates и payments относятся к Stage 10. Будущий distribution MAY передать точные локальные candidate bytes и evidence в штатный operator admission. [ANN-001](https://github.com/codemonster-ru/annabel/blob/522cf78271b7e36283048b0a345c723560cb66e1/docs/cms/architecture-standard.md) · [ANN-002](https://github.com/codemonster-ru/annabel/blob/522cf78271b7e36283048b0a345c723560cb66e1/docs/cms/administration-standard.md) · [ANN-003](https://github.com/codemonster-ru/annabel/blob/522cf78271b7e36283048b0a345c723560cb66e1/docs/cms/asset-management-standard.md) · [ANN-004](https://github.com/codemonster-ru/annabel/blob/522cf78271b7e36283048b0a345c723560cb66e1/docs/cms/theme-standard.md) · [ANN-005](https://github.com/codemonster-ru/annabel/blob/522cf78271b7e36283048b0a345c723560cb66e1/docs/cms/component-standard.md) · [ANN-006](https://github.com/codemonster-ru/annabel/blob/522cf78271b7e36283048b0a345c723560cb66e1/docs/cms/module-standard.md) · [S1–S6](https://github.com/codemonster-ru/annabel/blob/522cf78271b7e36283048b0a345c723560cb66e1/docs/cms/security-hardening.md) · [Roadmap](https://github.com/codemonster-ru/annabel/blob/522cf78271b7e36283048b0a345c723560cb66e1/docs/cms/development-roadmap.md#L152-L188)

## 2. Термины и идентичность

- **Extension identity** — существующий ID в namespace своего типа. Служебное представление `(kind, ID)` MUST сохранять ID и правила его сравнения. Persisted Page component types и migration basenames MUST сохранять принятые форматы.
- **Artifact tuple** — type, ID, version и exact tree digest в формате соответствующего стандарта. Одна утверждённая версия одного ID MUST указывать на одни байты. Изменение байтов MUST получить новую версию. Build archive digest и integrity хэши ресурсов относятся к другим объектам.
- **Installed pin** — признаваемая domain state точная версия и digest установленного модуля. **selection** — authoritative theme tuple для ready asset generation с settings и activation revisions. **availability** — результат проверки prepared registry, active owners и exact configuration.
- **Deployment pins** — набор exact release identity, affected admission tuples, asset generation, theme snapshot/selection, component enrollment и registry digest, связан с confirmed installation. Поколение ресурсов, hash registry, owner pins и schema versions MUST проверяться отдельно.
- **Author API, manifest schema, data schema** — самостоятельные измерения. Source PHP policy, manifest schema и negotiated author API MUST проверяться отдельно от version артефакта. Применённые migration claims, settings schema/fingerprint, settings revisions, component instance schema и Page revisions MUST оставаться в своих доменах.
- **Contribution** — определение, доступное как часть других admitted bytes. Optional component MUST иметь собственный component tuple и exact owner module pin, включая подтверждённый contained subtree. Отдельно поставляемый компонент в этом профиле MUST использовать закреплённый S3 carrier. Он не получает installation row вне владельца. Replacement owner требует отдельного контракта, поскольку меняет ownership. Built-in modules, System и `annabel/*` components MUST идти через trusted release.
- **Operation plan** — снимок намерения, ожидаемых состояний и проверок. **Operation attempt** — подтверждённый durable переход с одним operation ID. **Writer fence** — проверяемый запрет новых affected writes с завершением начатых транзакций и сохранением запрета после crash/restart. **Readiness** — проверка exact target до начала обычного трафика.
- **Matching backup** — проверенно восстанавливаемый набор исходных данных, private installation receipt, deployment pins и подтверждённая граница committed writes. Это recovery point на конкретной installation.

[S3 identity и recovery](https://github.com/codemonster-ru/annabel/blob/522cf78271b7e36283048b0a345c723560cb66e1/docs/cms/module-admission.md#L56-L175) · [Theme identity](https://github.com/codemonster-ru/annabel/blob/522cf78271b7e36283048b0a345c723560cb66e1/docs/cms/theme-standard.md#L41-L101) · [Component owner и document](https://github.com/codemonster-ru/annabel/blob/522cf78271b7e36283048b0a345c723560cb66e1/docs/cms/component-standard.md#L24-L63) · [Module identity](https://github.com/codemonster-ru/annabel/blob/522cf78271b7e36283048b0a345c723560cb66e1/docs/cms/module-standard.md#L8-L47)

## 3. Состояния и переходы

| Ось | Допустимый переход и инвариант |
| --- | --- |
| Artifact | Candidate → Admitted после operator verification. Candidate MUST оставаться вне runtime, preview и исполняемых путей. Invalid или incompatible tuple MUST получить blocker. Наличие файла не подтверждает admission. |
| Module installation | Absent → Installed disabled → Enabled. Enable MUST проверить полную runtime eligibility. Enabled → Disabled по S1 и guards. Update → Installed disabled с новым точным pin. Disabled → Uninstalled with retained data только после reverse dependency и reference checks. Reinstall → Installed disabled. Legacy без достоверного pin MUST пройти S3 adoption и оставаться disabled до explicit enable. |
| Theme | Admitted → Available в exact prepared ready generation. Available ⇄ Selected по ANN-004 selection/revision. Available → исключена из deployment только после выхода из selection. System MUST оставаться пригодным operator recovery path в поддерживаемом deployed generation. |
| Component | Approved subtree + admitted owner → Enrolled в protected deployment. Enabled exact owner и matching registry/assets дают Available. Removal/unavailability MUST сохранить Page documents. Normal removal MUST доказать, что все persisted references валидны в целевом deployment. |
| Assets | Published → Ready после HTTPS/integrity verification. Runtime MUST использовать свой pinned generation. Retired и Withdrawn регулируются ANN-003. Withdrawal снимает выдачу старых URLs и требует explicit operator action. |
| Operation | Prepared → Applying → Verified → Completed. До мутации MAY Aborted. Неоднозначный эффект, неполный cutover или недоказанная готовность MUST выставить recovery required либо сохранить недвусмысленно gated active state до продолжения. Module schema pending сохраняется отдельно до schema postconditions. |

Состояния берутся из действующих authorities. Отображаемые unavailable, incompatible, recovery и retained data MUST выводиться из проверяемых фактов. Отсутствие registration row само по себе не доказывает retained data. Rejected preflight MUST оставить authoritative state прежним. При любой конфликтующей картине исполнитель MUST ограничить affected dispatch и writes до согласования.

## 4. Полномочия

| Участник | Правило |
| --- | --- |
| Publisher | MAY предоставить локальные bytes, публичную метаинформацию и recovery instructions. Publisher metadata MUST NOT предоставлять operator или CMS authority. |
| Deployment operator | Единственный участник, который MAY допустить исполняемые артефакты, писать в защищённые deployment roots, подготовить/закрепить assets и registry, управлять maintenance/writer fence, переключать release, reconcile между поколениями, выполнять recovery и открывать ingress. |
| Permanent superadministrator | Module install/update MUST выполняться в operator-controlled maintenance по exact confirmed plan после подтверждения permanent superadministrator с действующей S1 authority и recent confirmation. Enable/disable/uninstall и same-generation theme activation MUST требовать действующую S1 authority и recent confirmation. Возобновление saved grants требует предусмотренного S1 согласия. |
| Delegated administrator | MAY видеть только разрешённый inventory, менять settings или использовать preview/редактирование по действующим grant. MUST NOT получать право сменить исполняемый deployment или recovery. |
| PHP-FPM | MAY читать protected artifact bytes и выполнять разрешённые CMS DB mutations. MUST NOT иметь effective write к executable roots, registry, admissions, asset store, release/config или traversed protected parents. Private runtime/Setup paths остаются в S2/S3 authority. |

S2 Setup MUST оставаться закрытым у установленной системы. До получения operator authority Setup MUST оставаться изолированным от DB и optional lifecycle inventory. HTTP actions MUST применять ANN-002 и S1 server-side authorization, same-origin/CSRF, revision handling, безопасные ошибки и no-store. UI MUST использовать опубликованный CodeMonster UI и release-owned JavaScript. [S1 authorization](https://github.com/codemonster-ru/annabel/blob/522cf78271b7e36283048b0a345c723560cb66e1/docs/cms/authorization.md) · [S2/3 local evidence](https://github.com/codemonster-ru/annabel/blob/522cf78271b7e36283048b0a345c723560cb66e1/docs/cms/security-register.md#L32-L91) · [ANN-002](https://github.com/codemonster-ru/annabel/blob/522cf78271b7e36283048b0a345c723560cb66e1/docs/cms/administration-standard.md#L12-L111)

Вход и recovery-доступ сохраняют bundled routes, проверку установки, обязательную схему,
проверку installation registry и права S1. Полная проверка optional admissions и
обход candidates выполняются по требованию операции, использующей inventory.
Pending recovery доступен через разрешённые management routes. Точное runtime
eligibility, карантин артефактов и writer fence применяются в прежней области.
Уточнение [ANN-006](module-standard.md) действует для coordinated profile
после отдельного принятия ANN-007 и завершения Stage 9.

## 5. Планирование и подтверждение

1. Реализация MUST предоставлять read-only preflight и operation preview с точным выбранным local admitted tuple. Допускаются bounded parsing, integrity checks, read-only inventory и SQL. Candidate/provider/template/migration/seed или module settings callback MUST NOT исполняться во время общего preflight. Проверка не меняет production state. Вспомогательный reviewed dry-run MAY проверять конкретное преобразование на точных pins в отдельном доверенном контуре.
2. План MUST связывать действие, затронутые ID, точные source/target tuples, installation/database и release identity, текущие revisions и fingerprints, effective CMS/Framework/PHP/API/UI compatibility, hard и reverse dependencies, component references по всем persisted Page states, target schema/settings, required migrations, asset generation, component registry, writer/backup requirements и blockers. Неизвестные данные MUST обозначаться. Apply при непроверяемой обязательной предпосылке запрещён. Универсальный package resolver не является частью контракта.
3. Preview MUST показать разницу, влияние на activation/grants, данные и доступность, обязательства operator и план восстановления. Apply MUST проверять текущую authority и подтверждённый plan fingerprint/срок, затем перечитать затронутое состояние под соответствующими locks. Изменение source/target, versions, revisions, refs, dependency graph, authority или hashes, существенное для операции, MUST отвергать план до мутации. HTTP stale outcome SHOULD использовать 409 и стабильный безопасный reason. Для новой попытки требуется обновлённый preview и подтверждение. Применимость marker MUST переживать повторное появление прежнего tuple после intervening uninstall/reinstall. Использовать текущую revision или равносильное доказательство изменения.
4. Финальный план cutover MUST содержать точные подготовленные deployment pins или проверенное повторное использование тех же pins. Preliminary preview MAY перечислить недостающие prepared resources. Подготовка MUST использовать изолированное staging и полномочия оператора. Допускается проверить и пометить поколение готовым в staging для сборки registry, сохранив production pins, ready и retention state до cutover. Scratch staging MAY быть повторно использован только после сверки digest, source и pinned result.

## 6. Установка, активация и обновление

1. Admission MUST сохранять S3/ANN-004 operator approval и проверку actual bytes в protected storage. Module install MUST установить только выбранную exact admission, применить допустимый schema plan и оставить disabled. Theme installation означает включение exact admission в подготовленное поколение. Component enrollment MUST связать exact subtree, owner и applicable ANN-003 assets с подготовленным registry. Enrolled component доступен только при совпадении eligible owner.
2. Module update MUST выбирать явно указанную совместимую новую version/digest из local admission history. Matching source installed pin MUST подтверждаться. Automatic preferred/latest substitution запрещён. Dependency ordering MUST использовать ANN-006 hard graph. Нельзя автоматически ставить, обновлять или активировать dependency. Для runtime требования должны быть enabled и совместимы. Для schema применяются supported S3 требования к установленным схемам. Enabled dependents блокируют обычное обновление owner. Для защищённого перехода с двумя deployments целевой owner MUST быть явно активирован под закрытым writer fence. Staging и readiness MUST подтвердить, что с новым exact owner сохраняется eligibility каждого ранее включённого потребителя.
3. Долгая операция MUST удерживать writer fence до проверенного завершения. До первой доменной мутации MUST быть durable intent и verified pre-operation recovery point. S1 state change/audit, S3 pending и ownership claims MUST фиксировать согласованно до DDL. Где применим общий InnoDB commit, security audit и short state change MUST фиксироваться в нём. Stage 9 normative guarantee покрывает FPM/CLI guard и operator gate при смене release. Filesystem publication, deploy config, store state и MySQL рассматриваются как наблюдаемые отдельные checkpoints.
4. Migration identity MUST сохранять historical basename/batch, owner and exact hash claims, включая retained claims после uninstall. MUST отклоняться collision, неоднозначное legacy history, changed claimed bytes, потерянные ранее обязательные записи и неподтверждённое ownership. Bundled, Setup и optional schema writers MUST сериализоваться на одну confirmed installation. Setup runner сохраняет S2 receipt. Actual schema/data postconditions MUST проверяться до завершения, включая случай MySQL implicit DDL commit.
5. Module settings переходят только по reviewed owner transformation или доказанной совместимости без изменения данных. Theme reconcile MUST сверять fingerprint и ревизии, сохранять snapshots и показывать incompatible keys без значений. Restore theme settings MUST добавлять новую ревизию. Component update MUST сохранять ANN-005 IDs и Page document integrity. Совместимый renderer update SHOULD оставить persisted bytes неизменными. Изменение instance schema MUST использовать утверждённое преобразование, private recovery material, CAS и подтверждённый результат. Все источники Page writes MUST быть ограждены.
6. Activation MUST проверить matching ready assets/HTTPS, registry generation/digest, exact owner pins, theme selection and revisions, runtime graph, applied schema и актуальную authority. Runtime MUST видеть согласованную комбинацию. Пока проверка целевой версии идёт, operator gate не допускает обычные writes. Пока целевой referenced component недоступен, обычное открытие affected трафика и writers запрещено. После module install/update требуется explicit enable, включая подходящий шаг в maintenance до readiness. Theme change в одном generation MAY идти через существующий S1/CAS. Обновление selectable deployment version между поколениями требует operator cutover.
7. Перед reopen MUST проверить exact deployment на свежих workers, S2 Setup closure, Public/Admin readiness, scoped integrity, component inventory и отсутствие старого dispatch. MUST зафиксировать durable readiness и возможность открытия writers. Ответ completed MUST соответствовать наблюдаемому результату, а timeout MUST направлять к тому же operation status. При сомнении на границе reopen recovery MUST учитывать возможные committed writes.

Короткие изменения MAY использовать один доменный commit без полного deployment drain при неизменных deploy pins, отсутствии DDL/cross-resource mutation и доказанной сериализации с затронутыми writers. Guard, revision checks и S1 audit сохраняются. [ANN-006 lifecycle](https://github.com/codemonster-ru/annabel/blob/522cf78271b7e36283048b0a345c723560cb66e1/docs/cms/module-standard.md#L169-L207) · [Theme Operations](https://github.com/codemonster-ru/annabel/blob/522cf78271b7e36283048b0a345c723560cb66e1/docs/cms/theme-operations.md) · [Component Operations](https://github.com/codemonster-ru/annabel/blob/522cf78271b7e36283048b0a345c723560cb66e1/docs/cms/component-operations.md) · [Readiness и assets](https://github.com/codemonster-ru/annabel/blob/522cf78271b7e36283048b0a345c723560cb66e1/docs/cms/installation.md#L287-L392)

Опубликованный Database 2.3.0 передаёт CMS выбранное действие, фазу, соединение, точный basename и фактический путь. CMS сверяет protected path и digest на `BeforeLoad`, `BeforeExecute`, `AfterExecute` и перед изменением истории на `BeforeHistoryWrite`. Для seed последние изменения истории отсутствуют. Блокировка привязана к серверу MySQL, схеме и `CONNECTION_ID()` фактического соединения. Другой объект PDO или другая сессия требуют остановки текущего запуска. Проверки перед инициализацией истории сохраняются отдельно. Setup сохраняет запись pending и batch 1, optional path сохраняет claims и pending до DDL. Нативные команды используют штатный реестр Framework и общий migration repository.

При потере lock или connection guard MUST остановить дальнейшие runner-controlled mutations. Guard не может прервать произвольный уже исполняющийся PHP method, отменить MySQL implicit DDL commit или закрепить байты между проверкой и `require`. Immutable deployment и operator/FPM authority остаются обязательными. Неоднозначный результат обрабатывается в Recovery B. После implicit DDL commit проверяют фактическую схему и историю до новой попытки. `migrate:status` остаётся штатной диагностикой вне пофайловых checkpoints. Generic `db:wipe` и `db:truncate` блокируются в CMS bootstrap.

## 7. Deactivation, uninstall и retention

Normal module disable MUST проверять enabled reverse deps и references. Uninstall MUST также требовать disabled и отсутствие любых installed dependents. S1 управляет dormant и retired grants. Uninstall MUST сохранять owned data, claims, history и settings revisions. Reinstall MUST проверить exact admitted identity, claims и историю, сохранить retained rows и оставить модуль disabled. Повторное enable MUST соблюдать S1.

Перед удалением selected theme MUST выбрать System в исходном совместимом поколении. Settings snapshots, exact prior tuples и архивы MUST быть доступны для восстановления в пределах утверждённой retention policy. Изъятие component enrollment MUST учитывать все persisted references. Документы MUST сохраняться, если утверждённая schema/content migration не требует их проверяемого изменения. Emergency quarantine MAY использовать отдельно подтверждённый ограниченный operator path с явным degradation и сохранением документов, audit и incident reference. Он не даёт разрешения обойти normal guards при cleanup.

Asset retire MUST соблюдать ANN-003 cache lifetime, retained minimum и verified independent archive, а также не удалять live или recovery-required generation. Withdraw MUST быть отдельным incident action с explicit confirmation. Обычный uninstall MUST NOT автоматически удалять retained business data, исторические basenames, ownership claims, snapshots или Page content. Permanent purge находится вне Stage 9.

Местный профиль MUST хранить завершённые операции минимум 365 дней,
recovery backups минимум 30 дней после завершения операции и incident
evidence минимум 365 дней после разрешения инцидента. Активные recovery
points MUST сохраняться до разрешения операции независимо от возраста.
Owned business data, claims, migrations и theme settings snapshots
сохраняются по утверждённой политике без автоматического удаления.
S1 audit и ANN-003 применяют действующие сроки. Эти минимумы не
предписывают удаление по календарю.

## 8. Конкуренция, журнал и audit

Реализация MUST гарантировать один effective apply на confirmed installation. Все затронутые HTTP и CLI entry points MUST применять общий coordination/fencing contract, в том числе при смене release roots. Область advisory lock ограничена одной целевой MySQL instance и connection. Loss of lock/connection MUST прерывать дальнейшую мутацию. Невозможность получить lock или проверить ожидаемую phase MUST отвергать конкурирующее действие. Режим maintenance переживает crash процесса и restart и разрешает только оговорённые Management/readiness действия.

Durable journal MUST содержать op ID, scope/installation, operation kind и actor authority, exact source/target versions/digests, deployment and registry pins, expected revisions, precondition fingerprint, monotonic phase/revision, checkpoints/result, bounded failure category, recovery profile/point, backup reference и correlation ID. Progress MUST обновляться только после сверки ожидаемой фазы и ревизии. Запись должна позволять извлечь outcome по op ID после caller timeout. Повтор того же ID и fingerprint MAY вернуть прежний результат или продолжить только доказанно безопасный шаг с должной authority. Изменение identity/action/target с тем же ID MUST отклоняться. Устаревший plan не возобновляется как applying attempt.

Recovery receipts MUST отличать намерение, проверенный postcondition и неопределённый исход. Журнал и lock MUST оставаться согласованными при handoff в другой процесс. Перед restore, способным перемотать MySQL journal, MUST сохранить private incident evidence, exact pins, изменившиеся claims и security audit вне области restore. При восстановлении исходного контекста сохраняются его действующие записи и incident history попытки. Runtime SHOULD обходиться его существующим bounded domain snapshot и operator gate без обхода operation history на обычном HTTP пути.

S1 security audit MUST сохранять свою authority, роль транзакций, redaction и safe denial. Operation journal отражает ход процесса, а ссылка correlation MAY связывать его с S1 записью. Оба хранилища и UI MUST исключать credentials, tokens, cookies, settings values, private user content, неочищенные exceptions и private paths. Transform preimages содержат данные и MUST защищаться как часть backup, вне operation progress. [S1 contract](https://github.com/codemonster-ru/annabel/blob/522cf78271b7e36283048b0a345c723560cb66e1/docs/cms/authorization.md) · [S1 transaction и audit](https://github.com/codemonster-ru/annabel/blob/522cf78271b7e36283048b0a345c723560cb66e1/applications/annabel-cms/app/Modules/Auth/Services/AccessTransaction.php#L24-L89)

## 9. Failure semantics и recovery

| Профиль | Обязательное условие | Допустимый recovery |
| --- | --- | --- |
| A · до committed mutation | Source domain state всё ещё точен, side effects ограничены intent/scratch и проверены. | Abort, безопасная очистка staging по текущим retention rules, закрытие intent. Если доказательств отсутствия committed effects мало, исход классифицируется как B/C. |
| B · частичная мутация при writer fence | Существует подтверждённая quiescent точка, а schema, data, assets, registry или config завершены частично. | Keep fence. Resume с проверенного idempotent suffix, verified roll-forward, approved repair или verified matching restore. Неизвестное состояние DDL MUST отправляться на operator review. |
| C · target завершён до reopen | Целевые доменные postconditions доказаны, live writes ещё невозможны. | Повтор readiness/cutover или matching restore к quiescent source с полным набором pins. Reopen только после подтверждения согласованного результата. |
| D · новые committed writes | Имеется новый commit либо возможен commit из-за неоднозначной границы открытия. | Оградить writers, сохранить current backup/evidence. Предпочтителен roll-forward на current DB. Restore прежнего backup требует доказанного полного восстановления всех committed writes и проверки новых revisions. MAY ограниченный read-only при доказанной совместимости и фактическом запрете каждого write path. |

Процесс, прерванный между MySQL DDL и history/log, MUST считаться неоднозначным до сопоставления фактической схемы, журналов и данных. Автоматический `down()`, повтор неизвестного `up()` или очистка pending/claims для продолжения запрещены. Сбой asset publish, ready/state, registry publication, pin switch или readiness MUST проверяться по фактическим exact bytes и receipts до resume. Успешный статус одной системы не завершает общий переход. При невозможности восстановить совместимую пару и доказать отсутствие потери данных оператор MUST удержать maintenance или доказанный scoped read-only.

Восстановление MUST сохранять либо доказанно воссоздавать installation ID/receipt/target, protection и schema history, claims, active/recovery assets, exact theme/settings revisions, component enrollment/registry, Page documents и projections, актуальные access state и данные расширений. При Profile D запрещено использовать restore, который теряет новые committed пользовательские записи. Manual operator intervention MUST оставлять аудируемую точку и чтение безопасного результата. Клиентам продолжают применяться stable, bounded errors без внутренних paths. Runtime при несогласованных обязательных pins MUST отказать управляемо, включая предусмотренный 503. [S3 recovery](https://github.com/codemonster-ru/annabel/blob/522cf78271b7e36283048b0a345c723560cb66e1/docs/cms/module-admission.md#L157-L175) · [Installation state](https://github.com/codemonster-ru/annabel/blob/522cf78271b7e36283048b0a345c723560cb66e1/docs/cms/installation.md#L168-L224) · [Reference roll-forward и read-only](https://github.com/codemonster-ru/annabel/blob/522cf78271b7e36283048b0a345c723560cb66e1/docs/cms/component-operations.md#L111-L138)

## 9.1. Manifest подготовленного перехода v1

Защищённое описание MUST использовать JSON с уникальными ключами.
Точные байты описания ограничены 16 КиБ и идентифицируются полным
SHA-256. Оператор публикует его рядом с общей блокировкой установки
после проверки целевого stage. Установка связывает описание с S2 ID
и хэшем DB identity. Поля `module` и `action` ограничены утверждёнными
операциями install/update. `source` и `target` содержат отдельные
`release`, `assets`, `registry`, exact owner version/digest/state,
theme ID/version/digest, selection/settings revisions и schema
fingerprint, а также хэш полного structured Page inventory. `schema`
связывает reviewed migration plan. `component` выбирает совместимый
переход или рассмотренную FAQ v1→v2 migration. `checkpoints` содержит
обязательную последовательность проверок.

После подписанного preview оператор закрывает writers и связывает
описание с `operation`, fingerprint подтверждённого плана и `recovery`
в отдельной versioned записи. Такой формат позволяет подписать точные
байты описания без самоссылки fingerprint. Продолжение MUST отказать
при несовпадении exact revision, phase, installation, checkpoint или
protected deployment pins. Manifest MUST содержать только данные
утверждённых операций. Пути, executable expressions и callbacks
отклоняются проверкой формата.

Перед активацией referenced carrier S1 MUST подтвердить отдельное
действие по тому же operation ID и ожидаемой ревизии. Если требуется
повторная аутентификация, её узкий protected control применяет штатный
S1 после проверки связанного целевого шага. Readiness использует
отдельный GET-only control с ephemeral session storage. Обычный
ingress не получает privileged FastCGI параметров. Оператор
проверяет FPM routing и точную конфигурацию новой release tree перед
reopen. Закрытое состояние переживает прерывание процесса. Доказательство
durability при потере питания остаётся отдельной квалификацией.

Для Recovery B проверка логического состояния MUST предшествовать
открытию writers. Оператор сохраняет journal, claims, audit и историю
схемы отдельно от восстанавливаемой БД. Для Recovery D проверяется
отдельная текущая резервная точка с новыми committed writes. Поддержанный
локальный профиль сверяет точную структуру и все строки таблиц с primary
key, matching deployment pins и сохранность current committed writes.
Восстановление и reopen проверяются отдельно. Представления, routines,
triggers, events, дополнительные topology и durability при потере питания
требуют отдельной квалификации. Scoped read-only из Recovery D предусмотрен
контрактом как отдельная опция и не поддерживается текущим A8.
Квалифицированный путь Recovery D использует roll-forward с текущей БД.

## 10. Полные примеры операций

Обозначения `M1/M2`, `F1/F2`, `G1/G2` и `R1/R2` ниже представляют проверенные exact digests модуля/темы, готовых asset generations и prepared registries. Это placeholders. План обязан хранить фактические полные значения и остальные pins. Примеры описывают принятый локальный reference profile в пределах квалификации, указанной в записи приёмки Stage 9.

**1. Независимый модуль.** Publisher поставляет `example/minimal@1.0.0`. Operator проверяет и допускает `M1`, готовит или подтверждает reuse `G1/R1`, делает writer drain, matching backup и задаёт maintenance. Admin подтверждает exact absent → 1.0.0/M1. После перепроверки записаны intent и допустимая schema step, выполнен install disabled. По отдельному подтверждению enable делает exact модуль eligible. Readiness проверяет dispatch, S1 и Setup closure. Operator открывает writers после record verified, journal фиксирует completed. При stale state apply отклоняется без мутации. При ошибке после trusted step maintenance сохраняется до recovery B/C.

**2. Обновление Noticeboard с contribution.** Source owner `northstar/noticeboard@1.0.0/M1`, target `1.0.1/M2`. В обычном пути enabled `example/notice-reader` блокирует обновление owner. После подтверждённого отключения consumer требуется новый план. В coordinated deployment update совместимый consumer может оставаться enabled при проверенных source/target pins, закрытом writer fence, verified backup и доказанной eligibility для обоих exact owner tuples. Operator готовит `G2/R2` и сверяет настройки и все referenced Pages. Admin подтверждает exact update. Установленный target owner остаётся disabled до отдельной явной активации под fence. Target readiness на новых workers подтверждает dispatch и eligibility сохранённого consumer до reopen. Если DDL коммитится до history receipt, operator под fence сверяет схему, историю, claims и journal и выбирает verified completion/roll-forward либо matching restore. Неизвестный DDL автоматически не повторяется.

**3. Fieldnotes и removal.** Source `F1/G1` selected, target `F2/G2` admitted. Preview проверяет pinned settings revision и target fingerprint. При несовместимом поле apply блокируется до reviewed решения, snapshot F1 сохранён. При совместимом результате operator делает verified cutover и reconcile, при необходимости с явным подтверждением новой mapping, CAS записывает F2/G2, matching registry активен. После smoke открываются writers. Для удаления выбранной версии S1 admin переключает selection на System в G2, operator затем готовит generation без Fieldnotes и проходит preflight/readiness. Snapshots и archive сохраняются, прежние asset URLs соблюдают retention. Повторный выбор возможен после exact reinstall/reconcile.

**4. FAQ schema и post-live recovery.** FAQ carrier обновляется с R1/G1 до R2/G2. Preflight включает draft, scheduled, published и inactive Pages. Обычное удаление при хотя бы одной ссылке отклоняется. Под оградой operator выполняет утверждённое преобразование v1→v2 с source/target registry pins, preimages и CAS. После kill между коммитом Page и записью outcome retry сверяет revision и postimage. Несовпадение останавливает переход. Readiness проверяет все target rows и exact enabled carrier. После reopen пользователь сохраняет новую Page и settings. При позднем сбое operator сохраняет current backup и возвращает fence. Старый backup не применяется без verified replay. Roll-forward с compatible owner, R2/G2 и текущей DB сохраняет Page/settings writes. Scoped read-only допустим только после доказательства сохранности полного current контента и фактического запрета записи.

**5. Uninstall и reinstall.** Noticeboard disabled, ни одного installed dependent, ссылки разрешены утверждённым образом. S1 подтверждает uninstall с тем же expected revision/pin. Удаляются installation entry и grants, сохраняются owned rows, migrations, claims и прежние deployment pins по retention. После независимой проверки operator admission и admin confirmation тот же exact допустимый owner переустанавливается disabled. Existing rows/claims принимаются после identity verification, initializers сохраняют значения. Grants и runtime eligibility возвращаются только по штатным подтверждённым действиям.

## 11. Совместимость, conformance и версионирование

Реализация MUST сохранять PHP source policy ≥8.2, квалифицировать effective published production lock и его platform floor отдельно, выполнять ANN-001–006, S1–S6, D4/D5 и Setup isolation. Изменения ANN-007 MUST соблюдать публичные author contracts и существующие migration bytes. Независимые upstream API или новый deployment profile требуют отдельной квалификации. Runtime MUST проходить квалификацию по всем применимым опубликованным бюджетам производительности. Любое абсолютное превышение бюджета MUST оставаться зафиксированным как FAIL. Приёмка с явно утверждённым исключением владельца допускается только по [методике ANN-003](asset-management-standard.md#performance-qualification-method) и в точной области этого решения. Lifecycle planning, digest verification, writer drain, migrations, release switch, readiness и recovery измеряются отдельно. Прошлые exact artifact exceptions MUST NOT переноситься автоматически.

Для local conformance MUST документировать точные refs/locks/archive и независимую reproducible packaging, local authority и admission, state transitions, stale/ref/dependency отказ, реальный MySQL partial DDL, crash/concurrency boundaries, retention, recovery до и после live writes, применимые runtime/performance and browser checks. Manual accessibility (native Safari, VoiceOver, NVDA, Windows Contrast) и commercial deployment MUST указываться отдельными явными результатами. Автоматический WebKit не заменяет native Safari. Test failures и gaps остаются в evidence.

Версия ANN-007 не меняет версию расширения, schema Page, theme settings fingerprint или manifest/API версии ANN-004/005/006. Изменение operation format SHOULD иметь отдельную внутреннюю версию и поддерживать чтение старых активных attempts либо блокировать upgrade до их разрешения. Breaking behavior требует отдельного решения владельца, compatibility plan и приёмки. Новые distribution capabilities согласуются через ANN-008/009. [ANN-003 performance](asset-management-standard.md#performance-qualification) · [Stage 7 acceptance](https://github.com/codemonster-ru/annabel/blob/522cf78271b7e36283048b0a345c723560cb66e1/docs/cms/component-acceptance.md#L127-L185) · [Stage 8 A16](https://github.com/codemonster-ru/annabel/blob/522cf78271b7e36283048b0a345c723560cb66e1/docs/cms/module-acceptance.md#L83-L128)
