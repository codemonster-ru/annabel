# ANN-009 — Лицензирование расширений Annabel CMS

**Draft 0.2 · редакция от 7 декабря 2026 года.** Положения MUST, SHOULD и MAY применяются к wire profile `format:1`. Инженерная приёмка проводится в воспроизводимом изолированном профиле. Коммерческий ввод принят как отдельная отложенная задача. [ANN‑008 Draft 0.2](ANN-008-Extension-Distribution-Standard-Draft-0.2.ru.md) · [Решения владельца](stage-10-completion.ru.md#решения-владельца)

## 1. Область и разделение полномочий

V1 обслуживает Free и Perpetual use with time-limited updates для first-party Modules, Themes и отдельных Components через dedicated carrier по ANN-008. Free MUST пройти требования ANN-008 и ANN-007 без обращений к licensing service, license grant и activation. Первая платная выдача подтверждает purchase/holder вне CMS. Остальные модели и payment/billing вне профиля.

Issuer определяет commercial rights, ANN-008 определяет доверенный exact target, S2 подтверждает installation ID, S3/ANN-004 осуществляет admission, ANN-007 управляет runtime state и recovery. License documents MUST NOT выдавать S1 grants, право изменять deployment или executable roots, право обходить dependency/ownership guards, доступ к DB или запуск кода. Setup agreement и авторские licence metadata остаются под своими существующими контрактами. [S2][s2] · [ANN-007][ann7]

## 2. Сущности и права

| Объект | Authority и идентичность |
| --- | --- |
| Product/version | Exact `productId` и `targetRef` из подписанного ANN-008 catalogue. `publishedAt` неизменен и учитывается при доступе к обновлениям. |
| License / holder | `licenseId` — opaque 128-bit lowercase hex. Issuer хранит отдельный holder ref и commercial state. CMS не получает holder PII. |
| Installation | `installationId` — подтверждённый S2, 32 lowercase hex. Подтверждение соответствует существующим installation state и DB receipt. |
| Activation | Opaque `activationId` той же длины — production slot. `activationGeneration` строго растёт при новой binding этого slot. Reference model допускает один production slot per license. |
| Entitlement | Вычисленное право на exact target и действие для действующей generation. Grant, status и timestamps — отдельные признаки. |
| Root, grant, status, response | Документы §4. Подписанные документы могут быть переданы приватно и проверены публичными ключами. Authorization credential и bearer существуют отдельно от wire signatures. |

Commercial grant содержит `model:"perpetual_with_updates"`, exact `baseTargetRef`, `updateWindow` и `supportWindow`, закрытый объект `rights:{download,install,activate,continueUse,updates,support}` из booleans. В этой модели `continueUse:true`. Для `updates:true` или `support:true` соответствующее окно задаётся как `{start,end}` в UTC, start < end. Для false соответствующее окно null. Сервер MUST проверить exact base target при issue. Eligible версия либо exact base, либо тот же product и `updateWindow.start <= signed publishedAt < updateWindow.end`. Выход за cutoff ограничивает новые версии. Ранее eligible releases остаются скачиваемыми при свежих grant/status и отсутствии withdrawal. Renewal MAY расширить коммерческое окно через явное решение issuer. Фактические сроки, включая предпочтительные 12 месяцев, передаются в конфигурации владельца. Срок лицензии на использование и срок operational grant имеют разную семантику.

| Действие | Требование |
| --- | --- |
| Paid download | `download`, eligible target, fresh grant/status. Online GET дополнительно требует действующий scoped bearer, offline требуется доверенно полученный exact archive. |
| Paid admission и первый install/update | `install`, eligible target, ANN-008 freshness/withdrawal и защищённый participation scope. Затем обычный S3/ANN-007. |
| Новый enable, first activation, re-enable, theme selection или новый carrier enrollment | `activate` для того же target/S2. Подготовка carrier для lifecycle сверяет also `install` при новом admission. Exact часть уже начатой и записанной операции подчиняется §8. |
| Continue use и support | Обычная работа действующего runtime сохраняется. `support` и его окно используются в коммерческом потоке issuer и не управляют жизненным циклом. |

## 3. S2 binding и перенос

CMS MUST читать существующий confirmed S2 ID после его штатной проверки. Код создаёт ID как `bin2hex(random_bytes(16))`, связывает installation state и DB receipt. Host migration и disaster recovery той же установки сохраняют S2 только через поддержанный восстановительный путь. Если S2 видит другой DB server/receipt, ANN-009 не разрешает игнорировать mismatch. Domain change не расходует слот. Domain, IP, MAC, CPU serial и hardware fingerprint в binding не входят. Staging и независимый clone используют собственный S2 ID. Новая установка при прежнем license slot требует transfer или отдельной утверждённой активации. [InstallationState][installstate] · [InstallationJournal][installjournal] · [CmsInstaller][installer]

Копирование всех PHP, protected files и S2 DB state владельцем сервера может воспроизвести локальную identity. V1 проверяет scope и состояния выдачи и связывает их с наблюдаемым S2 ID. Offline proof не подтверждает уникальность физического host. Прежняя привязка становится terminal при серверном transfer, а offline copy узнаёт это после получения нового evidence или истечения freshness. Продолжение работы already active имеет семантику §8.

## 4. Wire encoding и документы

Применяется закрытая canonical UTF‑8 JCS envelope `{signed,signatures:[{kid,sig}]}` с detached Ed25519 over ASCII `ANNABEL-SIGNED-v1`, LF и JCS bytes поля `signed`. Issuer и type входят в подписанный объект. Роль ключа проверяется по закреплённому trust scope. Public key 32 bytes и signature 64 bytes, unpadded canonical base64url. Kid — SHA-256 raw bytes ключа. Для JSON действуют правила ANN-008 о duplicate decoded keys, invalid UTF‑8, JCS byte equality, unsigned safe integer lexemes и exact dates. License leaves/signature request имеют одну signature. Root до 64 КиБ, прочие envelopes ≤16 КиБ, depth ≤32, ≤4096 nodes на один envelope. Root ≤16 keys и ≤6 signatures, ≤32 consecutive accepted roots per attempt. JSON frames из нескольких envelopes ограничены §6. [JCS][jcs] · [Ed25519][ed] · [PHP Sodium][sodium]

### 4.1. Отдельная licensing authority

В защищённой конфигурации фиксируются `issuerId` (ASCII сегмент по ANN-008), допущенный publisher/product scope и pinned bootstrap. `licensing-root` имеет поля `{type,format,issuerId,rootVersion,epoch,issuedAt,expiresAt,keys,roles}`. Key records `{kid,publicKey,notBefore,notAfter}`, roles `{root,issuer}`, role value `{kids,threshold}`. Lists по ASCII kid. Root quorum 2 из 3 в reference, issuer role threshold 1 и 1–2 keys для плановой ротации. Root rotation последовательно по `rootVersion+1` с old/new quorum. Epoch может повыситься на 1 только по защищённому root update. Distribution keys, licensing keys и ephemeral request keys имеют отдельные scopes. Root и issuer private keys MUST NOT попадать в CMS. Root, issuer, database snapshot и application bundle с настоящей custody квалифицируются после reference.

### 4.2. Точные структуры

Все три issuer leaves имеют общие обязательные поля `{type,format,issuerId,epoch,productId,licenseId,installationId,activationId,activationGeneration,issuedAt,notBefore,expiresAt}`. Generation и counters — positive safe integers. `issuedAt <= notBefore < expiresAt`. Контекст scope одинаков для соответствующих ref и подтверждён текущими roots. Release digests — 64 lowercase hex.

| `signed.type` | Дополнительные обязательные поля |
| --- | --- |
| `license-grant` | `{grantSerial,model,baseTargetRef,rights,updateWindow,supportWindow}` со значениями §2. |
| `license-status` | `{grantSerial,statusSequence,state,revocationScope}`. State — `active,expired,deactivated,transferred,revoked`. При `revoked` scope `activation` или `license`. Во всех остальных состояниях null. Active связывает exact `grantSerial`, slot и generation. `expired` означает прекращение operational validity и может потребовать renewal. `transferred`, `deactivated` и `revoked/activation` закрывают прежнюю generation. `revoked/license` terminal для всего license ID. |
| `license-activation-response` | `{requestDigest,nonce,action,grant,status}`. Action `activate,renew,transfer`. `grant` и `status` — exact refs `{sha256,bytes}` к сопровождающим canonical envelopes. Response binding отражает результирующую generation, requestDigest — SHA-256 полной canonical request envelope из §5. |

В reference profile пределы составляют 365 дней для licensing root, 90 дней для grant, семь дней для status, 24 часа для request и activation authorization, 15 минут для download grant. Issuer response живёт до более раннего из исходных request expiry и 24 ч с момента ответа. Любая выдача привязана к действующему trust и signed expiry. Операционное время выбирается из локального PSR Clock. Max 5 минут future skew не дают активировать grant до начала интервала и не продлевают expiry. Действие оценивается по самому раннему применимому deadline. Профиль допускает перевыпуск при продлении ключа или срока grant без изменения ранее выданного коммерческого окна.

## 5. Подписанный request и offline round-trip

1. Операторский CLI MUST подтвердить штатный S2 и ожидаемый issuer, product, license ID и action, с локальным разрешением оператора на запрос. Создаёт случайные `requestId` и `nonce` по 16 bytes, кодирует lowercase hex, генерирует одноразовую Ed25519 key pair. Ключ подписывает только этот envelope. Приватный материал хранится лишь в памяти CLI на время подписи и затем удаляется. Pending store защищён, содержит публичный envelope, exact digest, S2 binding и deadline.
2. Закрытое signed body `{type:"license-request",format:1,issuerId,productId,licenseId,installationId,action,requestId,nonce,previous,clientKey,issuedAt,expiresAt}`. Action — `activate,renew,transfer`. `previous` null при activate и `{activationId,activationGeneration}` при renew/transfer. `clientKey` — canonical base64url transient Ed25519 public key. Ровно одна detached signature с kid этого key. Request validity ≤24 h. Issuer MUST проверить схему, размер, подпись, timestamps и текущую authority отдельно. Self-contained signature показывает контроль над ключом конкретного request.
3. Оператор сообщает holder exact request digest по подтверждённому приватному пути и передаёт request. Holder MUST аутентифицироваться перед issuer, сверить independently known digest, действие, product и S2 binding, затем authorise именно эту операцию. Одноразовая activation authorization привязана к holder, license, product, action и requestDigest. Request без такого approval или с mismatch MUST отказать. Подпись request сама не удостоверяет holder или уникальность машины.
4. Issuer MUST commit authorized operation и вернуть canonical signed response, grant и status. При offline — отдельные файлы или закрытый JSON frame без credentials. Верификатор MUST сверить bound pending request, nonce, exact envelope digest, current S2 identity, scope, validity и grant/status refs. Accepted response одновременно обновляет protected license projection и floors. Повтор exact import возвращает существующий результат. Несовпадающий digest, истёкший request или новая generation после прежнего ответа дают отказ.
5. Если прежний request/response утерян, holder MAY запросить authorized status/receipt и подтверждает новую попытку с новым request при необходимости. При offline import с устаревшими entitlement или distribution metadata нужен свежий signed export, который можно принести из другого доверенного канала. Already active runtime не требует нового импорта.

### Пример exact request

Payload записан по RFC 8785. Production randomness в примере заменена синтетическими значениями, часы закреплены тестовым профилем. Независимые PHP Sodium и Node crypto дают один и тот же envelope. [Вектор подписи](../../applications/annabel-cms/tests/fixtures/stage-10/README.md)

~~~json
{"action":"activate","clientKey":"11qYAYKxCrfVS_7TyWQHOg7hcvPapiMlrwIaaPcHURo","expiresAt":"2030-01-03T03:04:05Z","format":1,"installationId":"11111111111111111111111111111111","issuedAt":"2030-01-02T03:04:05Z","issuerId":"codemonster-test","licenseId":"00112233445566778899aabbccddeeff","nonce":"33333333333333333333333333333333","previous":null,"productId":"codemonster/noticeboard","requestId":"22222222222222222222222222222222","type":"license-request"}
~~~

## 6. Online operations и права на скачивание

Requests и signed responses идут по configured TLS authority и bounds ANN-008. Учетные секреты передаются только через `Authorization: Bearer <opaque>`, ограничены scope, сроком и holder authority. Credentials v1 не включаются в URL/query/stdout/argv, фронтенд или журналы. Storage issuer MUST хранить secret verifier для high-entropy credentials. Публично проверяемые signed документы содержат связуемые идентификаторы и отправляются по приватному операторскому каналу. Коллекции лицензий не публичны.

| Метод и path | Body и успешный ответ |
| --- | --- |
| `GET /v1/licensing/roots/{rootVersion}` | Очередной `licensing-root`. 404 означает отсутствие следующего опубликованного корня. |
| `POST /v1/licensing/activations` | Signed `license-request` action activate → `{response,grant,status}` с тремя exact canonical envelopes. |
| `POST /v1/licensing/renew` | Signed request action renew → тот же frame для нового serial, с сохранённым binding при обычном renewal. |
| `POST /v1/licensing/transfer` | Signed request action transfer, signed `previous` и новый S2 ID → frame новой generation. |
| `POST /v1/licensing/status` | `{format:1,issuerId,productId,licenseId,installationId,activationId,activationGeneration,requestId}` → signed `license-status` для authorized binding. |
| `POST /v1/licensing/deactivate` | Тот же body + `expectedGrantSerial` → signed terminal status. Предыдущее право больше не открывает paid download. |
| `POST /v1/licensing/download-grants` | Тот же body + `targetRef,archiveSha256` → closed JSON `{targetRef,archiveSha256,expiresAt,token}` по приватному TLS. Действительность token закреплена server state и контрольным событием. |

Signed request ≤16 КиБ. Online frame с тремя signed envelopes ≤52 КиБ, остальные JSON bodies ≤16 КиБ, TLS headers в пределах профиля транспорта. Response media type `application/json` и `Cache-Control: private, no-store`. Выпуск лицензии и итоговый отзыв v1 MAY выполнять отдельный issuer CLI той же программы через транзакционный service layer, без public issuer admin API. Verify endpoint для expiry не подключается к Public CMS. Ошибки используют bounded code `invalid_request`, `not_allowed`, `conflict`, `rate_limited`, `unavailable`. Foreign/missing license и activation не должны выдавать object ownership через различимый ответ. `409` по устаревшей версии или операции допустим только после проверки object authority.

Activation, renewal, transfer, revoke MUST атомарно закреплять slot/generation и issue facts, scoped consumption nonce/authorization и минимальный audit с commit в InnoDB. Idempotency связывает verified holder, route/action, request ID и SHA-256 полного body. Смена тела при том же ID отклоняется. Повтор exact ответа допускается в пределах исходной авторизации, запрещено выдавать истёкшие или уже отозванные полномочия. Для terminal результата доступен закрытый запрос holder по текущей authority. Status counters возрастают для каждого нового signed status. Повтор exact cached envelope сохраняет прежнюю sequence. При потере ответа выдачи download bearer MAY быть запрошен новый явный grant с инвалидированием утерянного, subject to current authority и idempotency журнала. Raw token для такого восстановления не сохраняется.

Download bearer MUST покрывать точные product/targetRef/archiveSha256, licence/activationGeneration и deadline. Gateway проверяет terminal/withdrawn/current generation при каждом новом разрешении. Употребление одного bearer допускается только для того же target в пределах approved bounded retry. In-flight передачу ограничивает deadline. Уже переданные bytes не отзываются. Backend immutable storage не раскрывает credential в ссылке и оставляет контроль выдачи у gateway.

## 7. Local verification, renewal и restore

Клиент MUST проверить authority roots, epoch/key/type/scope/signature, protected local floors, trusted clock, installation binding, activation generation, serial и статус. Active decision для нового права требует fresh grant и fresh status того же serial, compatible exact target и applicable прав. Зафиксированное terminal состояние MUST быть доступно для защиты даже после expiry envelope. При приёме нового terminal status проверяются scope, актуальная подпись/expiry и binding независимо от наличия unexpired grant. License-level terminal кодируется для license ID без возможности открыть новую generation. Восстановление прав после окончательного отзыва требует нового лицензионного ID и явного issuer решения.

При `license-status-online` CMS берёт защищённый снимок полномочий в короткой исключительной секции. Чтение credential и HTTPS-запрос выполняются после освобождения module lock. Перед локальным приёмом CMS MUST под новой исключительной блокировкой сверить того же оператора и S2, deployment и fence, состояние lifecycle первого подключения, participation, trust и текущую привязку лицензии. При изменении контекста ответ не обновляет локальные права. Проверка подписи, scope, срока, монотонности и terminal facts выполняется при применении ответа.

Клиент хранит highest root/epoch, generation, grantSerial и statusSequence с hash соответствующей полной оболочки, обработанные terminal facts и independently retained floor. Clock discrepancy, отсутствующий или более старый anchor при restore блокируют дальнейшие новые права. Expiration не стирает prior accepted denial. Обновлённый trust после issuer-key compromise требует reissue проверенных прав. Ни root epoch, ни renewal не сбрасывают terminal.

- **Renewal** увеличивает serial и подтверждает прежнюю binding. Окно обновлений меняется только по отдельному праву holder/issuer. Изменение generation оформляется отдельным activation/transfer.
- **Deactivation** завершает текущую generation и авторизации в той же транзакции. Она не исполняет CMS disable/uninstall.
- **Transfer** сверяет expected прежнюю generation, новый S2, exact signed request и полномочия holder. Commit закрывает старую generation, scoped download grants и activation authorization, затем повышает generation того же slot. Два конкурента с одним expected generation не получают два active slots.
- **Issuer restore** MUST сохранять exact release bindings, tombstones, root/sequence floors и весь terminal journal. Даже в сочетании с issuer re-key старый backup не может вернуть revoked licence или transferred generation. До сверки с independently known latest complete continuity authority issuance/status refresh/download остаются закрыты. [Восстановление с независимым witness](../../applications/codemonster-distribution/OPERATIONS.md#continuity-recovery) · [L10.28](stage-10-acceptance-matrix.ru.md#локальные-критерии)

## 8. Runtime, офлайн и expiry

Обычный Public MUST иметь ноль добавленных network/SQL/filesystem/signature операций. Setup MUST иметь ноль добавленного distribution/licensing I/O. Admin показывает ограниченный read-only статус из защищённой проекции, в target preflight допускается один bounded snapshot read и memoization. Ни grant, ни отрицательный статус не удаляют business data, Page documents, migration history, ownership claims, approved assets, owners или компоненты. Новые действия подчиняются authoritative participation mapping ANN-008. Операторский CLI может вызвать online service согласно explicit action.

| Состояние | Новое действие | Already active и recovery |
| --- | --- | --- |
| Fresh active / eligible | Разрешение только на выбранный exact target по применимому right, S3 и S1/ANN-007. | Штатный runtime. |
| Update window закрыто | Новые опубликованные за cutoff версии недоступны. Ранее eligible возможно при свежем праве и каталоге. | Использование приобретённой версии продолжается. |
| Expired, service outage, неизвестный отзыв | Свежий offline пакет и status допускают только действия внутри effective expiry. Дальше нужен новый signed набор. Grace для новых операций отсутствует. | Доступность Public, Admin recovery и начатых ANN-007 переходов сохраняется. |
| Known revoke, transferred, deactivated | Блокируется затронутая generation или license ID. Server отказывает новым downloads. | Установленная активная версия остаётся под operator incident policy. |
| Missing/invalid grant, unmatched binding, clock discrepancy или stale restore | Отказ с безопасным reason. Требуется fresh restore/renewal или supported transfer. | Состояние, данные и local recovery остаются под S2/S3/ANN-007. |
| Withdrawn security release | ANN-008 запрещает новые admission/install/enable. | Оператор оценивает безопасность под fence при незавершённой операции. |

Для полностью офлайн-выданного bundle окно нового права сокращается до min действующих metadata, корней, grant и статуса, обычно не более 24 ч freshness. Если distribution metadata обновляется независимо, неизвестный клиенту licensing revoke может оставаться ненаблюдаемым до 7 дней после последнего fresh active status. Current issuer/gateway отказывает новым online downloads после committed denial. Клиенту запрещено игнорировать уже подтверждённый terminal. Истечение проверяется в момент, когда новая mutation ещё может быть безопасно отклонена. Если trusted mutation уже началась, exact journal, fingerprint, actor authority, S1 confirmation, recovery/readiness действуют по ANN-007 без необходимости сети. Сигнал security withdrawal требует operator review под fence. Лицензионный статус не меняет Public rendering или CMS content selection.

## 9. Privacy, аудит и приёмка

Сервис получает opaque IDs, exact target/digest, confirmed S2 ID, generation, action, nonce/correlation и необходимый credential через TLS header. Transport видит IP для соединения. Domain binding, CMS users, Page, settings, DB config, installed inventory, CMS credentials и содержимое backup запрещены к отправке. Телеметрия и analytics отсутствуют. Holder данные принадлежат отдельному commercial контексту. Audit связывает actor role, scoped opaque refs, timestamps, state generation, decision/result и safe failure code. Network capture доказательства MUST быть redacted. Тестовый профиль использует раздельные роли и синтетические данные с указанным retention. Юридические и коммерческие сроки требуют решения владельца до ввода. [ANN-002][ann2] · [Профиль Distribution Server](../../applications/codemonster-distribution/OPERATIONS.md#retention-и-границы)

Пример полного цикла: holder выдаёт one-time authorization для первого `northstar/noticeboard` на подтверждённой установке. Issuer принимает signed request и выдаёт exact response bundle. Оператор верифицирует download, S3 admission и точный ANN-007 update. Наступление cutoff исключает новую версию с `publishedAt == end`. При переносе holder подписанный запрос нового S2 подтверждает отдельно, issuer отдаёт новую generation, старая online выдача закрывается. Без сети уже работающий сайт продолжает работу, новый paid target ждёт fresh evidence.

Инженерная приёмка требует независимые byte vectors и раздельный связанный HTTPS/CLI/CMS профиль с тестовыми ключами и лицензиями. Обязательны concurrent slot/transfer, отдельная деактивация, signed offline activate/renew/transfer, restore of participation и issuer terminal facts, withdrawal, clock discrepancy и сохранность already active runtime. Все применимые L10/M10 имеют отдельные результаты. [Матрица](stage-10-acceptance-matrix.ru.md) · [Повторная квалификация](stage-10-completion.ru.md#политика-повторной-квалификации)

До коммерческого ввода применяются C10.01–C10.05. Владелец отдельно утверждает production custody и ротацию, условия holder/support/retention, SLO, восстановление площадки и итоговый коммерческий выпуск. Wire evolution сохраняет known IDs, floors и terminal records, а несовместимые changes получают явный format bump. Статус **Draft 0.2** сохраняется до отдельной нормативной приёмки.

Владелец принял результаты связанного синтетического профиля с двумя S2, включая конкурентную выдачу одного слота, отдельную деактивацию, сквозные офлайн-продление и перенос и восстановление проекции с независимым witness. Подписанный отзыв закрывал новые права при сохранении проверенного Runtime и данных. C10.01–C10.05 отложены до коммерческого ввода с фактическим статусом NOT TESTED. [Принятые результаты](stage-10-acceptance-matrix.ru.md#дополнительные-инженерные-результаты-7-декабря-2026-года)

Состояние квалификации и область подтверждённых сценариев отражены в [контрольной точке Stage 10](stage-10-checkpoint.ru.md) и [матрице критериев](stage-10-acceptance-matrix.ru.md).

[ann2]: https://github.com/codemonster-ru/annabel/blob/1849d8f3228d73031debc2e48d4a834d972a9d6e/docs/cms/administration-standard.md
[ann7]: https://github.com/codemonster-ru/annabel/blob/1849d8f3228d73031debc2e48d4a834d972a9d6e/docs/cms/extension-lifecycle-standard.md
[s2]: https://github.com/codemonster-ru/annabel/blob/1849d8f3228d73031debc2e48d4a834d972a9d6e/docs/cms/installation.md#L168-L224
[installstate]: https://github.com/codemonster-ru/annabel/blob/1849d8f3228d73031debc2e48d4a834d972a9d6e/applications/annabel-cms/app/Support/Installation/InstallationState.php#L17-L50
[installjournal]: https://github.com/codemonster-ru/annabel/blob/1849d8f3228d73031debc2e48d4a834d972a9d6e/applications/annabel-cms/app/Support/Installation/InstallationJournal.php#L12-L51
[installer]: https://github.com/codemonster-ru/annabel/blob/1849d8f3228d73031debc2e48d4a834d972a9d6e/applications/annabel-cms/app/Modules/Setup/Services/CmsInstaller.php#L82-L135
[jcs]: https://www.rfc-editor.org/rfc/rfc8785.html
[ed]: https://www.rfc-editor.org/rfc/rfc8032.html
[sodium]: https://www.php.net/manual/en/function.sodium-crypto-sign-verify-detached.php
