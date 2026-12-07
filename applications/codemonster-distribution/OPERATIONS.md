# CodeMonster Distribution G5

Приложение выдаёт точные подписанные документы ANN‑008/009 Draft 0.2 и архивы Free/Paid. `app/Continuity` отвечает за InnoDB и внешний checkpoint, `app/Licensing` ведёт права и counters, `app/Distribution` публикует и проверяет immutable bytes. HTTP-вход находится в `public/index.php`. Published Annabel Container и Router связывают приложение с FPM. CLI и HTTP используют общие сервисы выдачи, публикации и восстановления.

## Сборка

В исходном monorepo запустите `python3 tools/build.py <new-runtime-dir> <new-archive.tar.gz>` в каталоге приложения. Composer устанавливает `--no-dev` из exact lock. Сборка проверяет принятый protocol manifest и переносит точные protocol/G2/source bytes в `shared`. Реестр копий сохраняется в `shared/source-manifest.sha256`. Generated files поставляются в архиве. Сборка допускает отключённую сеть при наличии exact dist ZIP в кэше. Распакованному runtime требуются только собственный `vendor`, PHP с PDO MySQL и Sodium, конфигурация площадки и управляемые хранилища. PHP 8.2–8.5 относится к исходникам. Production lock требует PHP ≥8.4.1 и нужные расширения.

## Локальный профиль

Используйте `reference/compose.yaml` как профиль частной сети. Подготовьте PHP-FPM образ с `pdo_mysql`, Sodium и `runuser`. Установите `DISTRIBUTION_RUNTIME`, `DISTRIBUTION_PRIVATE`, `DISTRIBUTION_TLS`, `DISTRIBUTION_MYSQL_SECRET`, `DISTRIBUTION_PHP_IMAGE` и свободный `DISTRIBUTION_SUBNET`. В `DISTRIBUTION_RUNTIME` распакуйте верифицированный архив. В `DISTRIBUTION_TLS` разместите защищённый `server.key` и `server.pem` для обоих SAN профиля. Доверенный CA поставляется клиенту отдельно. Compose создаёт отдельные MySQL и witness volumes. Контейнеры используют приватную сеть. За FPM-портами стоят два HTTPS virtual hosts с фиксированными путями до front controller.

Если bind mount площадки не сохраняет Linux UID/GID, подключите `-f reference/compose.linux-volume.yaml` после основного Compose-файла во всех командах этого проекта. Подготовьте `/g5` и права из таблицы внутри именованного volume через `docker compose run --rm --no-deps runtime sh`. Каталог `/g5/audit` должен существовать до запуска Nginx, который монтирует его как подкаталог того же volume. Reference runtime создаёт соседний `/g5/operation-audit` с владельцем commercial UID 2104, GID 2200 и режимом `0700`. Этот каталог используется только runtime и коммерческим оператором.

1. Запустите `docker compose up -d database` и дождитесь готовности MySQL. Деплой-оператор применяет `database/migrations/001_initial.sql` и `database/roles.sql` на одном MySQL instance. Он создаёт отдельные учётки и назначает соответствующие default roles, ограничив host scope подсетью приложения. DBA credentials остаются в процедуре миграции и restore.
2. Подготовьте `config/<role>.json` по `reference/profile.example.json` для `gateway`, `issuer`, `publisher`, `commercial`, `authorized`, `witness`, `recovery`. `dbPasswordFile` указывает на отдельный файл соответствующего UID, `serviceId` и `scope` совпадают у всех участников одной службы. `clockConfirmed` вводится оператором после проверки защищённого источника времени. Роли читают свои JSON и password-файлы с режимом `0400`. Изменения корней и конфигурации выполняются оператором с записью соответствующих digest.
3. Установите права по таблице ниже. Запустите `docker compose up -d runtime` и дождитесь witness и authorizer sockets. Выполните `issuer provision` с ролью `recovery` только при первичном вводе пустых схем и независимого хранилища. Затем `issuer rotate` закрепляет подготовленный pinned licensing root и проверенный issuer leaf. Запустите `docker compose up -d https`, подтвердите сеть, scope, SAN, CA и содержимое metadata endpoints.

Запускайте сервис по необходимости. После работы выполните `docker compose stop` с теми же файлами Compose и именем проекта, чтобы сохранить тома базы и witness.

| Authority | Доступ |
| --- | --- |
| Schema deployment / backup restore | DDL обеих схем, проверенный offline restore с сохранённым независимым witness |
| Gateway, UID 2101 | SQL SELECT, чтение проверенных blob, доступ к узкому Unix authorization endpoint |
| Issuer FPM, UID 2102 | Commercial role, чтение issuer leaf, подтверждение holder и выдача exact grants |
| Publisher, UID 2103 | `archives` и `intake`, metadata journal write |
| Commercial CLI, UID 2104 | Issuance, holder approval, revoke, sanitized status и retention |
| Authorizer, UID 2105 | Issuer plane, атомарно списывает ровно одну допустимую попытку перед выдачей deadline gateway |
| Witness publisher, UID 2106 | SQL SELECT, CAS на отдельно сохранённом witness |
| Recovery, UID 2107 | Проверяет журнал и восстанавливает materialized projection |

`archives` принадлежит publisher, `2750` с GID 2200 для чтения шлюзом. Опубликованные `.tar` и `.target.json` имеют `0440`; `publication.lock` принадлежит publisher. `intake` имеет `0700`. Родительские каталоги доступны на запись только доверенному оператору. Witness directories имеют `0700` для UID 2106. Issuer leaf хранится в `issuer`, группа 2201 доступна только issuer, authorized и commercial. Offline root/catalogue/freshness signing keys хранятся за пределами web plane. Nginx получает TLS key и каталог HTTP access logs, PHP-FPM не получает root/catalogue private keys. Ограничьте доверенный Linux IPC соответствующими группами. Witness daemon принимает exact committed checkpoint и проверяет ancestry, даже когда процессы, использующие сокет, предъявляют непригодную запись.

## HTTP

Metadata и signing envelopes передаются как `application/json`, archives как `application/x-tar`. У 200 есть точный `Content-Length`. Reference Nginx отключает compression, ranges и буферизацию архива. `Authorization` передаётся по HTTPS в header. Issuer принимает JSON тела до 16 КиБ, activation response ограничен протоколом. Ошибки содержат один bounded `code`. Потеря authority или недоступный witness возвращают `503`.

| Маршрут | Результат |
| --- | --- |
| `GET /v1/roots/{rootVersion}` | Точные published distribution root bytes или 404 |
| `GET /v1/licensing/roots/{rootVersion}` | Точные published licensing root bytes или 404 |
| `GET /v1/freshness` | Current signed freshness |
| `GET /v1/catalogues/sha256/{digest}` | Exact current catalogue по SHA‑256 |
| `GET /v1/artifacts/sha256/{archiveSha256}` | Exact published archive. Paid требует bearer, выданный для того же target и активной generation |
| `POST /v1/licensing/activations`, `/renew`, `/transfer` | Signed request после holder approval. Ответ содержит exact response, grant и status |
| `POST /v1/licensing/status`, `/deactivate` | Closed management body и exact signed status |
| `POST /v1/licensing/download-grants` | Exact targetRef, archiveSha256, expiresAt и краткоживущий token |

У Paid grant максимальный срок 900 секунд и три попытки. Срок дополнительно ограничен applicable signed scopes. Шлюз сначала проверяет exact file size и SHA‑256 на открытом inode. Затем authorized service под global row lock проверяет active generation, current published target, withdrawal, счётчик и witness. Успешное закрепление checkpoint завершает авторизацию попытки. Free авторизуется повторной проверкой current binding после открытия и хеширования файла. Начатый поток ограничен deadline и штатными network timeouts. Новый transfer/revoke/withdrawal блокирует новую авторизацию. Уже переданные байты принадлежат получателю.

## Publisher

1. `bin/publisher build` и `validate` используют принятую G2 сборку и извлечение. Сравните author tree, subtree, wrapper, compatibility и exact archive SHA.
2. `bin/publisher sign` читает закрытые offline key files и сохраняет canonical envelope в выбранный private output. `bin/publisher verify` принимает root с pin. При ротации добавьте successor root перед парой catalogue/freshness. Команда проверяет dual quorum и подписи текущих листьев.
3. `publish-archive` заново собирает exact author tree и связывает его с canonical targetRef, затем под publication lock записывает `.tar` и проверочную `.target.json`. Совпадающие bytes подтверждаются идемпотентно. После разрыва повторите exact команду и проверьте оба объекта.
4. `stage-catalogue` принимает independently pinned root, подписанный каталог и связанный freshness. Новый target должен иметь точный проверочный объект на диске. Проверяются classification, floors, immutable version bindings и permanent tombstones. `withdraw` закрепляет тот же staging с явным targetRef последнего перехода. После подтверждённого staging сервис закрывает новую выдачу до `refresh` с теми же signed bytes. История и tombstones сохраняются для восстановления.

## Issuer и ротация

`create-holder HOLDER [VALIDITY_SECONDS]` принимает случайный 256-битный credential в lowercase hex через закрытый stdin. Срок проверяется по подтверждённым часам и защищённому floor. В reference верхний предел и значение по умолчанию составляют 30 дней. Оператор может указать меньший срок. В момент `expiresAt` доступ прекращается. При наблюдении истечения issuer закрепляет terminal state через журнал и witness. Проверка момента истечения и запись terminal вместе с time floor проходят под одной блокировкой строки журнала. После подтверждения witness HTTP возвращает обычный отказ. Приватный аудит связывает отказ с тем же непрозрачным `decisionRef`, который записан как `operationId` события `holder_expire`. `inspect-holder HOLDER` возвращает поколение, сроки и состояние.

`rotate-holder HOLDER EXPECTED_GENERATION [VALIDITY_SECONDS]` принимает новый независимый секрет через закрытый stdin. `revoke-holder HOLDER EXPECTED_GENERATION` блокирует текущее поколение. Ротация сравнивает поколение и увеличивает его на единицу. Сроки и поколение при точном повторе успешной команды сохраняются. Ротация и отзыв закрывают ожидающие подтверждения и действующие download bearer данного держателя. Уже выданные подписанные лицензионные документы продолжают оцениваться по собственным срокам, scope и terminal facts. Новые download bearer ограничены как своим сроком, так и сроком секрета держателя. При потере секрета оператор подтверждает держателя независимым каналом и вводит новый секрет через `rotate-holder`. Закреплённые идентификаторы verifier прежних поколений препятствуют повторной выдаче того же секрета.

Исторические записи с одним verifier остаются в подтверждённой проекции как поколение 0 без права online-входа. Их исходный журнал хранит время записи. Проверенный срок выдачи появляется только после `rotate-holder HOLDER 0` с новым секретом и подтверждением держателя. Подготовьте независимый witness и резервную копию перед согласованным переходом всех процессов Distribution Server на текущую версию. Новые события лицензирования записываются с `format:2` и аудиторскими полями. Ранее записанные `format:1` воспроизводятся вместе с ними. Смешанные версии и откат к прежнему бинарнику после новых записей не поддерживаются.

Утверждение `approve` связывает holder, срок и отдельно подтверждённый digest canonical request. `issue` и `renew-windows` принимают exact commercial terms, `offline activate|renew|transfer` записывает signed frame в защищённый вывод. Online `renew` сохраняет commercial windows и увеличивает serial. Transfer повторно использует production slot с новой generation. `deactivate`, `revoke-activation`, `revoke-license` фиксируют terminal facts. `inspect` выдаёт ограниченные идентификаторы и counters. Повтор exact frame после потери ответа использует сохранявшийся подписанный результат, пока это допускают текущий scope и counters.

Distribution и licensing имеют разные root quorums 2 из 3. Для planned rotation подготовьте successor по canonical rules, проверьте прежний и новый quorum и exact pin. Publisher проверяет следующий root и связанные листья перед staged catalogue. Issuer запускает `rotate` с проверенной новой root config, затем переключает config issuer и authorized worker на новый leaf. Запрос от stale signer получает отказ. Проверяйте exact прежнюю и новую root версии по HTTP, сохранённый terminal status и закрытие старых полномочий. При потере quorum или последнего достоверного checkpoint требуются отдельные доказательства и процедура принятия authority.

## Continuity recovery

Checkpoint связывает serviceId, journalSeq, previous event identity, точную projection SHA, root/metadata floors и последовательность durable results. InnoDB transaction под `SELECT … FOR UPDATE` коммитит append-only event, изменение materialized state и exact signed result. Witness принимает только committed projection и следующий event, продолжающий его independently retained identity. Обычные HTTP операции закрываются при расхождении. Recovery сохраняет copy всей истории и отдельно получает подтверждённый witness. `issuer reconcile` завершает подтверждение одного committed suffix при полном непрерывном журнале. `issuer reconcile --restore-projection` снова строит точную проекцию из полностью подтверждённой истории. Сверьте sequence, materialized projection SHA, tombstones, terminal states и ключевые HTTP responses перед открытием доступа.

`bin/witness recover` применим только к interrupted anchor publication с separately confirmed revision и SHA‑256. Missing, corrupted, inaccessible и несовпадающий latest witness закрывают выдачу. Совместный rollback базы и её отдельного доверенного witness лежит вне квалифицированной модели. Process interruption tests не доказывают power-loss durability.

После перезапуска MySQL перезапустите `runtime`, чтобы witness установил новое соединение, и проверьте оба Unix sockets и exact checkpoint до открытия ingress. Если `runtime` пересоздан с другим IP, перезапустите `https` для разрешения upstream DNS.

## Retention и границы

События `format:2` связывают проверенную роль, действие, непрозрачные ссылки на область, поколение, время, решение и идентификаторы корреляции. Изменение проекции, событие аудита и точные подписанные результаты входят в один InnoDB commit. Новые полномочия выдаются после подтверждения witness. Отказы, недоступность и повторы без изменения состояния идут в журнал процессов с префиксом `distribution_decision`. Коммерческий CLI сохраняет этот поток в закрытом `operation-YYYY-MM-DD.log` каталога `operation-audit` рядом с настроенным `auditDirectory`. В reference это `/g5/operation-audit`, вне ingress mount `/g5/audit`. STDERR CLI сохраняет прежний формат одного кода причины. HTTP и gateway authorizer отправляют записи в журнал процесса. Извлекайте закрытые строки по префиксу, сохраняя разрешённые поля, timestamp и идентификаторы корреляции. Защитите хранение и просмотр журналов независимо от права выполнять запросы. Refusal logs сохраняются в операционном хранилище, SQL/witness подтверждает совершённые изменения.

Reference access audit содержит дату, статус и размер, хранится 14 дней. Экспорт sanitized operations хранится 90 дней. `issuer prune` чистит access logs старше 14 дней в `auditDirectory`, коммерческие operation logs старше 90 дней в закрытом соседнем каталоге и истёкшие 30 дней назад неиспользованные подтверждения или выдаваемые копии request receipts. Закрытые operation identities, подписанные результаты в authoritative journal, terminal facts, release bindings, tombstones и активные recovery receipts сохраняются. По итогам очистки проверьте успешный replay с тем же witness и доступность активного recovery. Bearer и holder credential передаются через защищённые каналы, в SQL хранится verifier. Reference использует синтетические данные и ключи. Коммерческие custody, правовые сроки, резервное копирование площадки и R06 остаются отдельной приёмкой.

Если старый профиль хранил `operation-*.log` в `/g5/audit`, перед переходом остановите ingress и issuer. Снимите перечень и SHA‑256 ранее собранных файлов решений. Перенесите их в `/g5/operation-audit` с владельцем UID 2104, режимом `0600` и проверкой совпадения содержимого. При совпадении имён сохраните обе копии и сверку происхождения. Оставьте access logs в прежнем каталоге. Происхождение старых записей отмечается отдельно. При возобновлении проверьте, что Nginx монтирует только access logs, а коммерческий CLI пишет в закрытый каталог.
