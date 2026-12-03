# Восстановление жизненного цикла расширений Stage 9

Перед recovery сохраните закрытый writer fence, проверьте его для обеих
release trees и зафиксируйте состояние внешних writers. Соберите exact
release, admission, asset, theme, component, schema и S2 evidence.
Сценарии и границы проверок приведены в
[принятом ANN-007](extension-lifecycle-standard.md) и
[Stage 9 Acceptance Record](extension-lifecycle-acceptance.md).

| Профиль | Действие оператора |
| --- | --- |
| A · мутация отсутствует | Подтвердить точное исходное состояние. Для schema attempt, у которого отсутствует committed S1/S3 preparation receipt и совпадают source pins, verify source readiness и выполнить `php bin/lifecycle abort OPERATION_ID PRIVATE_READINESS_RECEIPT`. |
| B · частичная мутация при writer fence | Оператор сохраняет доказательства фактической схемы и отметки migration history. Перед DB restore экспортирует incident-time journal, claims и S1 audit вне восстановления и вызывает `php bin/lifecycle quarantine OPERATION_ID`. Затем применяет verified matching restore или reviewed roll-forward после проверки каждого неизвестного шага. |
| C · целевой переход завершён до открытия | Подтвердить точный результат, совместимые assets и registry, сверить receipts и выполнить readiness. `finish` фиксирует durable authorization, затем наблюдение открытия. |
| D · новые записи или неопределённое открытие | Повторно закрыть writers, сохранить текущий backup/evidence и выбрать roll-forward с текущей БД. Restore прежнего набора разрешён только при доказанном полном replay и сверке всех committed writes. |

Если исход reopen остаётся неопределённым после durable authorization,
обычный повтор finish отказывает и сохраняет классификацию возможных live
writes. Автоматический повтор неизвестного `up()` или использование
`down()` не применяется. При восстановлении MySQL действуют требования
к точности receipts, private state, Pages, settings, access audit,
таблицам владельцев и историям миграций. Квалифицированный профиль
проверяет точную структуру, все строки таблиц с primary key, matching
pins, current committed writes и наблюдаемое завершение recovery и reopen.
Представления, routines, triggers, events, дополнительные topology и
устойчивость при потере питания квалифицируются отдельно.

Минимумы для принятого локального профиля: журнал completed 365 дней,
backup после завершения 30 дней, incident evidence после разрешения
365 дней. Активные recovery points сохраняются до разрешения.
Owned data, snapshots, claims и migration history остаются на месте.
Условия S1 audit и ANN-003 применяются в прежнем объёме. После истечения
минимального срока оператор отдельно решает вопрос хранения. Квалификация календарных сроков эксплуатации ведётся отдельно. Профиль
не предусматривает автоматическое удаление business data.

## Ревизия хранения и смена оператора

1. Зафиксируйте UTC-время ревизии. Выгрузите список журналов, резервных
   копий и incident exports из защищённого хранилища. Для сравнения
   используйте durable timestamps завершения операции или разрешения
   инцидента. Если отметка или связь с операцией недостоверна, сохраните
   объект до сверки.
2. Соберите pins текущего release, активных recovery points и ранее
   сохранённых restore receipts. Сохраните все соответствующие копии,
   evidence, asset generations и их зависимости независимо от возраста.
   Сверьте digest и доступность копий с независимой точки восстановления.
3. Примените минимумы 365 / 30 / 365 дней к оставшимся объектам. По
   истечении минимума внесите объект в список для ручного решения.
   Проверьте прежние условия ANN-003 для asset generations и срок
   хранения S1 audit отдельно. Оставьте данные приложения, claims и
   history в рабочей БД.
4. При смене оператора выдайте новому оператору отдельный доступ и
   проверьте на нём чтение защищённых записей и восстановление тестовой
   копии с проверкой digest. Зафиксируйте владельца recovery points и
   доступ к сохранённым asset generations. После подтверждения
   отзовите прежний доступ и проверьте, что UID FPM по-прежнему не может
   записать private evidence или operator pins. Перенос доступа не
   сбрасывает сроки хранения.

## Восстановление совпадающей пары

Перед мутацией после `bind-recovery` выполните
`capture-restore-source OPERATION_ID`. При частичной мутации используйте
`seal-restore-incident OPERATION_ID REVISION`. Команда закрывает старый
путь завершения и сохраняет incident export с journal, claims, текущим
списком таблиц, history и коррелированным S1 audit в защищённом
каталоге вне БД. До восстановления проверьте наличие и доступность
этого файла оператору.

При закрытых writers восстановите исходный matching backup.
Проверьте точную S2 identity и исходные release/asset/registry pins в
защищённых HTTPS пробах. `reopen-restored OPERATION_ID PRIVATE_READINESS_RECEIPT [CA]`
сверяет логическое состояние MySQL и Pages, пишет отдельное разрешение
на открытие и подтверждает его наблюдение. Отчёт о восстановленном
исходном состоянии имеет фазу Aborted. Оригинальный incident export
сохраняет точную историю сбоя.

## Roll-forward с текущими committed writes

После неопределённого открытия повторно закройте writers и сделайте
новый matching backup текущей БД и целевого runtime. Проверьте копию
backup отдельно и запишите digest текущего логического состояния в
checkpoint. `capture-roll-forward OPERATION_ID REVISION PRIVATE_CURRENT_CHECKPOINT PRIVATE_CURRENT_BACKUP`
проверяет отличие backup от исходного, compatible target и текущую
структуру и строки БД. `reopen-roll-forward OPERATION_ID REVISION PRIVATE_READINESS_RECEIPT [CA]`
сверяет тот же снимок, повторяет проверки target и фиксирует наблюдённое
открытие. Старую БД запрещено восстанавливать при возможных новых writes.

Если вмешательство затрагивает неподдержанный schema object или
проверка current state расходится с backup, сохраняйте maintenance.
Scoped read-only предусмотрен ANN-007 как опция, доступная только после
отдельной квалификации запрета записи и читаемости текущих данных. Для
текущего A8 при неопределённом исходе используется maintenance.
