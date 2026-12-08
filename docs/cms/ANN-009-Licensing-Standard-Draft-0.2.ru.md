# ANN-009 — Лицензирование расширений Annabel CMS

**Draft 0.2 · итоговая редакция для инженерной приёмки.** Владелец условно утвердил редакцию после выполнения оставшихся обязательных инженерных проверок. База нормативной сверки зафиксирована в текущей инженерной матрице. Положения MUST, SHOULD и MAY применяются к wire profile `format:1`. Инженерная приёмка проводится в воспроизводимом изолированном профиле. Коммерческий ввод принят как отдельная отложенная задача. [ANN‑008 Draft 0.2](ANN-008-Extension-Distribution-Standard-Draft-0.2.ru.md) · [Решения владельца](stage-10-completion.ru.md#решения-владельца)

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

В защищённой конфигурации фиксируются `issuerId` (ASCII сегмент по ANN-008), допущенный publisher/product scope и pinned bootstrap. `licensing-root` имеет поля `{type,format,issuerId,rootVersion,epoch,issuedAt,expiresAt,keys,roles}`. Key records `{kid,publicKey,notBefore,notAfter}`, roles `{root,issuer}`, role value `{kids,threshold}`. Lists по ASCII kid. Root quorum 2 из 3 в reference, issuer role threshold 1 и 1–2 keys для плановой ротации. Ротация root последовательно по `rootVersion+1` требует прежний и новый кворумы и независимо подтверждённый head. Epoch может повыситься на один только по защищённому root update. Distribution keys, licensing keys и ephemeral request keys имеют отдельные scopes. Root и issuer private keys MUST NOT попадать в CMS.

В reference оператор отдельно закрепляет licensing trust командой `bin/distribution license-trust-provision PROFILE DISTRIBUTION_ROOT LICENSING_ROOT` на подтверждённой S2. Оба файла проверяются по независимо полученным pins профиля. `bin/distribution license-root-rotate PROFILE SUCCESSOR_ROOT CONFIRMED_SHA256` принимает один последовательный преемник. Сценарии с фактической коммерческой custody подлежат отдельной проверке C10.02. [CLI CMS][distributioncli] · [Ротация issuer][issuerops]

### 4.2. Точные структуры

Все три issuer leaves имеют общие обязательные поля `{type,format,issuerId,epoch,productId,licenseId,installationId,activationId,activationGeneration,issuedAt,notBefore,expiresAt}`. Generation и counters — positive safe integers. `issuedAt <= notBefore < expiresAt`. Контекст scope одинаков для соответствующих ref и подтверждён текущими roots. Release digests — 64 lowercase hex.

| `signed.type` | Дополнительные обязательные поля |
| --- | --- |
| `license-grant` | `{grantSerial,model,baseTargetRef,rights,updateWindow,supportWindow}` со значениями §2. |
| `license-status` | `{grantSerial,statusSequence,state,revocationScope}`. State — `active,expired,deactivated,transferred,revoked`. При `revoked` scope `activation` или `license`. Во всех остальных состояниях null. Active связывает exact `grantSerial`, slot и generation. `expired` означает прекращение operational validity и может потребовать renewal. `transferred`, `deactivated` и `revoked/activation` закрывают прежнюю generation. `revoked/license` terminal для всего license ID. |
| `license-activation-response` | `{requestDigest,nonce,action,grant,status}`. Action `activate,renew,transfer`. `grant` и `status` — exact refs `{sha256,bytes}` к сопровождающим canonical envelopes. Response binding отражает результирующую generation, requestDigest — SHA-256 полной canonical request envelope из §5. |

В reference profile пределы составляют 365 дней для licensing root, 90 дней для grant, семь дней для status, 24 часа для request и activation authorization, 15 минут для download grant. Issuer response живёт до более раннего из исходных request expiry и 24 ч с момента ответа. Любая выдача привязана к действующему trust и signed expiry. Действие оценивается по самому раннему применимому сроку. Для подтверждённых локальных часов PSR Clock, floor, 300 секунд допустимого расхождения и строгих границ времени применяются правила ANN-008 §4. Профиль допускает перевыпуск при продлении ключа или срока grant без изменения ранее выданного коммерческого окна. [Правила времени ANN-008](ANN-008-Extension-Distribution-Standard-Draft-0.2.ru.md#4-root-ролевая-подпись-freshness-и-floors)

## 5. Подписанный request и offline round-trip

1. Операторский CLI MUST подтвердить штатный S2 и ожидаемый issuer, product, license ID и action, с локальным разрешением оператора на запрос. Создаёт случайные `requestId` и `nonce` по 16 bytes, кодирует lowercase hex, генерирует одноразовую Ed25519 key pair. Ключ подписывает только этот envelope. Приватный материал хранится лишь в памяти CLI на время подписи и затем удаляется. Pending store защищён, содержит публичный envelope, exact digest, S2 binding и deadline.
2. Закрытое signed body `{type:"license-request",format:1,issuerId,productId,licenseId,installationId,action,requestId,nonce,previous,clientKey,issuedAt,expiresAt}`. Action — `activate,renew,transfer`. `previous` null при activate и `{activationId,activationGeneration}` при renew/transfer. `clientKey` — canonical base64url transient Ed25519 public key. Ровно одна detached signature с kid этого key. Request validity ≤24 h. Issuer MUST проверить схему, размер, подпись, timestamps и текущую authority отдельно. Self-contained signature показывает контроль над ключом конкретного request.
3. Оператор сообщает holder exact request digest по подтверждённому приватному пути и передаёт request. Holder MUST аутентифицироваться перед issuer, сверить independently known digest, действие, product и S2 binding, затем authorise именно эту операцию. Одноразовая activation authorization привязана к holder, license, product, action и requestDigest. Request без такого approval или с mismatch MUST отказать. Подпись request сама не удостоверяет holder или уникальность машины.
4. Issuer MUST закрепить разрешённую операцию и вернуть canonical signed response, grant и status. Wire-результат для CMS — закрытый JCS frame `{response,grant,status}` без credentials. Верификатор MUST сверить связанный pending request, nonce, SHA-256 полной оболочки, действующую S2, scope, сроки и grant/status refs. При принятии ответа обновляются защищённые floors и согласованная проекция прав. Точный повтор импорта допустим при действующей привязке, свежих документах и совпадающих counters и байтах. Несовпадающий digest, истёкший request и устаревшие generation или serial дают отказ.
5. Если прежний request/response утерян, holder MAY запросить authorized status/receipt и подтверждает новую попытку с новым request при необходимости. При offline import с устаревшими entitlement или distribution metadata нужен свежий signed export, который можно принести из другого доверенного канала. Already active runtime не требует нового импорта.

### Команды reference-профиля

| Действие | Штатный вход |
| --- | --- |
| Создать pending request | `bin/distribution license-request PROFILE PRODUCT_ID LICENSE_ID ACTION [PREVIOUS_ACTIVATION_ID PREVIOUS_GENERATION]` возвращает digest и срок. Для holder экспортируются точные байты защищённого `request-<REQUEST_DIGEST>.json`. Поля previous обязательны при renew и transfer. |
| Подтвердить holder и выполнить запрос | `bin/issuer approve HOLDER REQUEST_FILE APPROVED_SHA256 DEADLINE_UTC` связывает подтверждённый digest и holder. Затем оператор использует `bin/distribution license-online PROFILE REQUEST_DIGEST` или отдельный офлайн-вызов `bin/issuer offline ACTION HOLDER REQUEST_FILE PRIVATE_RESPONSE_FILE`. |
| Принять результат офлайн | `bin/distribution license-import PROFILE REQUEST_DIGEST ACTIVATION_FRAME` принимает frame от issuer. Приём отдельного подписанного статуса использует `bin/distribution license-status-import PROFILE PRODUCT_ID LICENSE_ID SIGNED_STATUS`. Далее `import-paid` проверяет уже опубликованную защищённую проекцию и комплект Distribution по ANN-008. |

Онлайн-команды CMS читают секрет holder из защищённого stdin и передают в TLS header. Оператор сохраняет pending request и точный результат до окончания применимого повтора. Issuer CLI исполняется с назначенными коммерческими полномочиями. [CLI CMS][distributioncli] · [CLI issuer][issuercli]

### Пример exact request

Payload записан по RFC 8785. Production randomness в примере заменена синтетическими значениями, часы закреплены тестовым профилем. Независимые PHP Sodium и Node crypto дают один и тот же envelope. [Вектор подписи](../../applications/annabel-cms/tests/fixtures/stage-10/README.md)

~~~json
{"action":"activate","clientKey":"11qYAYKxCrfVS_7TyWQHOg7hcvPapiMlrwIaaPcHURo","expiresAt":"2030-01-03T03:04:05Z","format":1,"installationId":"11111111111111111111111111111111","issuedAt":"2030-01-02T03:04:05Z","issuerId":"codemonster-test","licenseId":"00112233445566778899aabbccddeeff","nonce":"33333333333333333333333333333333","previous":null,"productId":"codemonster/noticeboard","requestId":"22222222222222222222222222222222","type":"license-request"}
~~~

## 6. Online operations и права на скачивание

Requests и signed responses идут по configured TLS authority и bounds ANN-008. Идентификационный секрет holder и download bearer имеют разные назначения. Оба передаются по сети только через `Authorization: Bearer <opaque>` и MUST применяться в ограниченных scope, сроке и полномочиях holder. Проверка срока полномочия операции применяется дополнительно к сроку действия самого секрета. Credentials v1 не включаются в URL/query/stdout/argv, фронтенд или журналы. Storage issuer MUST хранить secret verifier для high-entropy credentials. Публично проверяемые signed документы содержат связуемые идентификаторы и отправляются по приватному операторскому каналу. Коллекции лицензий не публичны.

| Метод и path | Body и успешный ответ |
| --- | --- |
| `GET /v1/licensing/roots/{rootVersion}` | Очередной `licensing-root`. 404 означает отсутствие следующего опубликованного корня. |
| `POST /v1/licensing/activations` | Signed `license-request` action activate → `{response,grant,status}` с тремя exact canonical envelopes. |
| `POST /v1/licensing/renew` | Signed request action renew → тот же frame для нового serial, с сохранённым binding при обычном renewal. |
| `POST /v1/licensing/transfer` | Signed request action transfer, signed `previous` и новый S2 ID → frame новой generation. |
| `POST /v1/licensing/status` | `{format:1,issuerId,productId,licenseId,installationId,activationId,activationGeneration,requestId}` → signed `license-status` для authorized binding. |
| `POST /v1/licensing/deactivate` | Общий body запроса status и `expectedGrantSerial` → signed terminal status. Завершившаяся generation теряет право на новую Paid-загрузку. |
| `POST /v1/licensing/download-grants` | Общий body запроса status и `targetRef,archiveSha256` → closed JSON `{targetRef,archiveSha256,expiresAt,token}` по приватному TLS. Действительность token закреплена server state и контрольным событием. |

Signed request ≤16 КиБ. Online frame с тремя signed envelopes ≤52 КиБ, остальные JSON bodies ≤16 КиБ, TLS headers в пределах профиля транспорта. Response media type `application/json` и `Cache-Control: private, no-store`. Выпуск лицензии и итоговый отзыв v1 MAY выполнять отдельный issuer CLI той же программы через транзакционный service layer, без public issuer admin API. Verify endpoint для expiry не подключается к Public CMS. Ошибки используют bounded code `invalid_request`, `not_allowed`, `conflict`, `rate_limited`, `unavailable`. Foreign/missing license и activation не должны выдавать object ownership через различимый ответ. `409` по устаревшей версии или операции допустим только после проверки object authority.

Activation, renewal, transfer, deactivation и revoke MUST атомарно закреплять применимые slot/generation, факты выдачи, использование подтверждённой авторизации и минимальный аудит в InnoDB. Серверный ответ на новую выдачу возвращается после закрепления независимого witness. Idempotency связывает аутентифицированного holder, route/action, request ID и SHA-256 полного body. Смена тела при том же ID отклоняется. Точный повтор подписанного результата допускается в исходной авторизации при актуальных состоянии, counters и сроках. Для terminal результата доступен закрытый запрос holder по текущей authority. Status counter возрастает для каждого нового signed status. Повтор ранее подписанного envelope сохраняет прежнюю sequence.

Для download bearer при потере ответа допустим новый явный grant с новым request ID после повторной проверки полномочий. Выдача закрывает прежние открытые grants для того же license ID, generation и targetRef. Сервер хранит verifier. Повтор старого запроса bearer получает conflict, а точный перенос signed result из журнала применим к подписанным статусам и activation frames.

Download bearer MUST покрывать точные product/targetRef/archiveSha256, license ID, activation ID, activation generation и срок. Gateway проверяет terminal state, withdrawal, текущую generation и срок при каждом разрешении новой передачи. Один bearer разрешает до трёх попыток только для того же target. Начатый поток ограничен сроком и утверждёнными сетевыми временными пределами. Уже переданные bytes сохраняются у получателя. Приватный immutable storage выдаёт платную нагрузку через gateway, credential передаётся только в header.

### Жизненный цикл секрета держателя

В reference профиле верхний предел и значение по умолчанию составляют 30 × 86 400 секунд. Оператор может назначить меньший положительный срок. Держатель может запросить обновление через штатную операторскую ротацию. Срок заканчивается на исключительной границе `expiresAt` и применяется к полномочию аутентификации. Сроки и terminal facts лицензии, слота, подписанных документов и signing keys оцениваются самостоятельно по §2, §4 и §6. Для определения срока секрета используются подтверждённые часы и защищённый floor по ANN-008 §4. Локальные лицензионные floors описаны в §7. Владелец утвердил контракт credentials 8 декабря 2026 года.

Команда `bin/issuer create-holder HOLDER [VALIDITY_SECONDS]` создаёт положительное поколение. Ротация через `rotate-holder HOLDER EXPECTED_GENERATION [VALIDITY_SECONDS]` сравнивает ожидаемое поколение с текущим и закрепляет новое. Отзыв через `revoke-holder HOLDER EXPECTED_GENERATION` терминален для указанного поколения секрета. После отдельного подтверждения держателя оператор может выпустить следующий секрет штатной ротацией. Прежний секрет остаётся отозванным. Оператор использует полномочия commercial и закрытый stdin для нового случайного 256-bit секрета. Подтверждённая история verifier препятствует повторной выдаче прежнего секрета. Ротация и отзыв закрывают ожидающие approvals и открытые download bearer этого держателя. Новый online download bearer MUST истекать не позже действующего секрета держателя. [CLI issuer][issuercli] · [Эксплуатация][issuerops]

Для защищённого online-действия поколение секрета держателя, срок и полномочия MUST перепроверяться в транзакции. При наблюдаемом истечении терминальное состояние, time floor и аудит входят в один InnoDB commit. После подтверждения независимым witness операция возвращает общий `not_allowed`. При недоступной квитанции действует `unavailable`, выдача закрыта. Откат часов, replay и восстановление проекции сохраняют подтверждённый терминальный факт. Недоступность holder при потере секрета разрешает отдельное подтверждение holder оператором и явную ротацию с новым секретом.

Исторический verifier без подтверждённого срока сохраняется в поколении 0. Прежде действовавший online credential получает обычный HTTP 403 до штатной `rotate-holder HOLDER 0`. Оператор заранее подтверждает держателя независимым каналом и выполняет ротацию с новым секретом при согласованном переходе. Держатель запрашивает необходимые approvals и bearers заново. Лицензионные записи и история используют исходную идентичность. Подписанные документы по HTTPS сохраняют wire `format:1`. [Решение владельца](stage-10-completion.ru.md#решения-владельца)

Перед переходом оператор при закрытом ingress и остановленных старых писателях сверяет подтверждённый SQL head с независимым witness и закрепляет восстановимую копию обеих SQL-схем. Согласованно заменяет issuer, commercial, authorizer, gateway, publisher, recovery и witness одной проверенной версией. После готовности MySQL запускает runtime, проверяет оба локальных сокета и выполняет `issuer reconcile` в роли recovery. При открытии ingress MUST совпадать checkpoint, terminal facts и отпечатки сохранённых результатов. Действующий CMS Runtime продолжает использовать ранее подтверждённое состояние по §8.

Подтверждённые аудируемые решения лицензирования и жизненного цикла credentials MUST записываться во внутренний журнал с `format:2`. Неаудируемые события метаданных и технических переходов сохраняют свои схемы. Wire envelopes и checkpoint независимого witness сохраняют `format:1`. Восстановление MUST читать записи журнала `format:1` и `format:2` и сверять их с последним независимым witness. После первой подтверждённой записи `format:2` используется совместимый бинарник и актуальная подтверждённая история. Оператор оставляет выдачу закрытой при расхождении и восстанавливает проекцию штатным `issuer reconcile --restore-projection` по полной подтверждённой истории. [Эксплуатация][issuerops] · [Состояние приёмки](stage-10-engineering-acceptance.ru.md)

## 7. Local verification, renewal и restore

Клиент MUST проверить authority roots, epoch/key/type/scope/signature, protected local floors, trusted clock, installation binding, activation generation, serial и статус. Active decision для нового права требует fresh grant и fresh status того же serial, compatible exact target и applicable прав. Зафиксированное terminal состояние MUST быть доступно для защиты даже после expiry envelope. При приёме нового terminal status проверяются scope, актуальная подпись/expiry и binding независимо от наличия unexpired grant. License-level terminal кодируется для license ID без возможности открыть новую generation. Восстановление прав после окончательного отзыва требует нового лицензионного ID и явного issuer решения.

При `license-status-online` CMS берёт защищённый снимок полномочий в короткой исключительной секции. Чтение credential и HTTPS-запрос выполняются после освобождения module lock. Перед локальным приёмом CMS MUST под новой исключительной блокировкой сверить того же оператора и S2, deployment и fence, состояние lifecycle первого подключения, participation, trust и текущую привязку лицензии. При изменении контекста ответ не обновляет локальные права. Проверка подписи, scope, срока, монотонности и terminal facts выполняется при применении ответа.

Клиент хранит highest root/epoch, generation, grantSerial и statusSequence с hash соответствующей полной оболочки, обработанные terminal facts и independently retained floor. Clock discrepancy, отсутствующий или более старый anchor при restore блокируют дальнейшие новые права. Expiration не стирает prior accepted denial. Обновлённый trust после issuer-key compromise требует reissue проверенных прав. Ни root epoch, ни renewal не сбрасывают terminal.

- **Renewal** увеличивает serial и подтверждает прежнюю binding. Окно обновлений меняется только по отдельному праву holder/issuer. Изменение generation оформляется отдельным activation/transfer.
- **Deactivation** завершает текущую generation и авторизации в той же транзакции. Она не исполняет CMS disable/uninstall.
- **Transfer** сверяет expected прежнюю generation, новый S2, exact signed request и полномочия holder. Commit закрывает старую generation, scoped download grants и activation authorization, затем повышает generation того же slot. Два конкурента с одним expected generation не получают два active slots.
- **Issuer restore** MUST сохранять exact release bindings, tombstones, root/sequence floors и весь terminal journal. Даже в сочетании с issuer re-key старый backup не может вернуть revoked licence или transferred generation. До сверки с independently known latest complete continuity authority issuance/status refresh/download остаются закрыты. [Восстановление с независимым witness](../../applications/codemonster-distribution/OPERATIONS.md#continuity-recovery) · [L10.28](stage-10-acceptance-matrix.ru.md#локальные-критерии)

## 8. Runtime, офлайн и expiry

Обычный Public MUST иметь ноль добавленных distribution/licensing network/SQL/filesystem/signature операций. Setup MUST иметь ноль добавленного distribution/licensing I/O. Действующие проверки ANN-003 для ресурсов и проверки writer fence по ANN-007 применяются в своих областях. Admin показывает ограниченный read-only статус из защищённой проекции, в target preflight допускается один bounded snapshot read и memoization. Ни grant, ни отрицательный статус не удаляют business data, Page documents, migration history, ownership claims, approved assets, owners или компоненты. Новые действия подчиняются authoritative participation mapping ANN-008. Операторский CLI может вызвать online service согласно explicit action.

| Состояние | Новое действие | Already active и recovery |
| --- | --- | --- |
| Fresh active / eligible | Разрешение только на выбранный exact target по применимому right, S3 и S1/ANN-007. | Штатный runtime. |
| Update window закрыто | Новые опубликованные за cutoff версии недоступны. Ранее eligible возможно при свежем праве и каталоге. | Использование приобретённой версии продолжается. |
| Service outage или отзыв, о котором локальный узел ещё не получил доказательство | Новое офлайн-действие допустимо только при действующих signed metadata, grant, status и всех прочих применимых проверках. | Локальный runtime и recovery действуют по ANN-007. |
| Effective expiry | Для нового действия нужен свежий signed набор. Grace-период для новых операций отсутствует. | Already active и подтверждённые операции recovery сохраняют штатную семантику ANN-007. |
| Known revoke, transferred, deactivated | Блокируется затронутая generation или license ID. Server отказывает новым downloads. | Установленная активная версия остаётся под operator incident policy. |
| Missing/invalid grant, unmatched binding, clock discrepancy или stale restore | Отказ с безопасным reason. Требуется fresh restore/renewal или supported transfer. | Состояние, данные и local recovery остаются под S2/S3/ANN-007. |
| Withdrawn security release | ANN-008 запрещает новые admission/install/enable. | Оператор оценивает безопасность под fence при незавершённой операции. |

Для офлайн-действия пределом служит самый ранний срок действующих metadata, корней, ключей, grant и status. Окно конкретного комплекта ограничено freshness максимум в 24 часа с выпуска. При независимом обновлении distribution metadata пока неизвестный клиенту licensing revoke может оставаться ненаблюдаемым до срока последнего принятого active status. Максимум status в reference составляет семь дней. После committed denial issuer/gateway отказывает новым online downloads. Клиент сохраняет силу уже подтверждённого terminal. Перед первой доверенной мутацией CMS повторно проверяет действительность. Если trusted mutation уже началась, exact journal, fingerprint, actor authority, S1 confirmation и recovery/readiness действуют по ANN-007 без необходимости сети. Сигнал security withdrawal требует operator review под fence. Public rendering и CMS content selection сохраняют свои доменные правила.

## 9. Privacy, аудит и приёмка

Сервис получает opaque IDs, exact target/digest, confirmed S2 ID, generation, action, nonce/correlation и необходимый credential через TLS header. Transport видит IP для соединения. Domain binding, CMS users, Page, settings, DB config, installed inventory, CMS credentials и содержимое backup запрещены к отправке. Телеметрия и analytics отсутствуют. Holder данные принадлежат отдельному commercial контексту. Аудит MUST связывать actor role, scoped opaque refs, timestamps, state generation, решение и результат, а при отказе — безопасный код причины. Для приёмки проверяется связь этих полей с применимым решением в доступных журналах. Сетевые доказательства MUST исключать секреты и запрещённые к передаче данные. Тестовый профиль использует раздельные роли и синтетические данные с указанным retention. Юридические и коммерческие сроки требуют решения владельца до ввода. [ANN-002][ann2] · [Профиль Distribution Server](../../applications/codemonster-distribution/OPERATIONS.md#retention-и-границы)

Для утверждённого жизненного цикла private audit связывает применимые решения issue, approve, renew, transfer, revoke и download с поколением лицензии или секрета. Поле поколения секрета заполняется при установленной связи с этим секретом. Подтверждённое изменение ссылается на свидетельство commit и exact result, если результат применим. Подтверждённый отказ из-за истечения содержит в приватном аудите `decisionRef`, непрозрачную ссылку на `operationId` соответствующего события истечения. Для неидентифицированного запроса фиксируются только достоверно известные ограниченные поля. Внешний ответ сохраняет общий код авторизации. Старые подтверждённые записи остаются доступными для восстановления в своей схеме. В нативной приёмке обязательны отказ на границе срока, отзыв, ротация, подтверждение после восстановления и join защищённого отказа с терминальной записью без раскрытия секрета.

Пример полного цикла: holder выдаёт one-time authorization для первого `northstar/noticeboard` на подтверждённой установке. Issuer принимает signed request и выдаёт exact response bundle. Оператор верифицирует download, S3 admission и точный ANN-007 update. Наступление cutoff исключает новую версию с `publishedAt == end`. При переносе holder подписанный запрос нового S2 подтверждает отдельно, issuer отдаёт новую generation, старая online выдача закрывается. Без сети уже работающий сайт продолжает работу, новый paid target ждёт fresh evidence.

Инженерная приёмка требует независимые byte vectors и связанный HTTPS/CLI/CMS профиль с раздельными ролями, тестовыми ключами и лицензиями. Обязательны concurrent slot/transfer, отдельная деактивация, signed offline activate/renew/transfer, восстановление participation и issuer terminal facts, withdrawal, clock discrepancy и сохранность already active runtime. По каждому применимому L10/M10 фиксируются точные артефакты, результат и границы доказательства. Недоступные внешние проверки сохраняют фактические статусы. [Матрица](stage-10-acceptance-matrix.ru.md) · [Повторная квалификация](stage-10-completion.ru.md#политика-повторной-квалификации)


Квалификация issuer накапливает журнал и защищённую проекцию с независимым witness. Для прямого сравнения времени и CPU MUST использовать одинаковый подтверждённый снимок, ширину проекции, роли запросов и устройство хранения. Проверяются подписанные ответы, SQL, аудит, witness и точный повтор. Кандидат PR №45 сохраняет порядок SQL commit, продвижения witness и выдачи ответа, а также оба формата журнала. Для последовательных status-запросов действует утверждённый p95 полного HTTPS ≤2 с в указанной в матрице геометрии постоянного профиля. Результат на временном носителе учитывается в отдельной диагностической серии. [Измерения и бюджет](stage-10-engineering-acceptance.ru.md#бюджет-эксплуатации-issuer)

До коммерческого ввода применяются C10.01–C10.05. Владелец отдельно утверждает production custody и ротацию, условия holder/support/retention, SLO, восстановление площадки и итоговый коммерческий выпуск. Wire evolution сохраняет known IDs, floors и terminal records, а несовместимые changes получают явный format bump. Статус **Draft 0.2** сохраняется до выполнения условий нормативной приёмки.

Владелец принял результаты связанного синтетического профиля с двумя S2, включая конкурентную выдачу одного слота, отдельную деактивацию, сквозные офлайн-продление и перенос и восстановление проекции с независимым witness. Подписанный отзыв закрывал новые права при сохранении проверенного Runtime и данных. В референсном cutover PR №43 сверены 27 старых событий, отказ до ротации поколения 0, прежние права и сохранность подписанных результатов при восстановлении смешанного журнала. Итоговая серия W10 на постоянном профиле подтвердила p95, подписанные ответы, аудит и сохранность состояния независимого witness после перезапуска. C10.01–C10.05 отложены до коммерческого ввода с фактическим статусом NOT TESTED. [Принятые результаты](stage-10-acceptance-matrix.ru.md#дополнительные-инженерные-результаты-7-декабря-2026-года) · [Инженерная матрица](stage-10-engineering-acceptance.ru.md)

Состояние квалификации и область подтверждённых сценариев отражены в [контрольной точке Stage 10](stage-10-checkpoint.ru.md) и [инженерной матрице](stage-10-engineering-acceptance.ru.md).

[distributioncli]: ../../applications/annabel-cms/bin/distribution
[issuercli]: ../../applications/codemonster-distribution/bin/issuer
[issuerops]: ../../applications/codemonster-distribution/OPERATIONS.md#issuer-и-ротация
[ann2]: https://github.com/codemonster-ru/annabel/blob/1849d8f3228d73031debc2e48d4a834d972a9d6e/docs/cms/administration-standard.md
[ann7]: https://github.com/codemonster-ru/annabel/blob/1849d8f3228d73031debc2e48d4a834d972a9d6e/docs/cms/extension-lifecycle-standard.md
[s2]: https://github.com/codemonster-ru/annabel/blob/1849d8f3228d73031debc2e48d4a834d972a9d6e/docs/cms/installation.md#L168-L224
[installstate]: https://github.com/codemonster-ru/annabel/blob/1849d8f3228d73031debc2e48d4a834d972a9d6e/applications/annabel-cms/app/Support/Installation/InstallationState.php#L17-L50
[installjournal]: https://github.com/codemonster-ru/annabel/blob/1849d8f3228d73031debc2e48d4a834d972a9d6e/applications/annabel-cms/app/Support/Installation/InstallationJournal.php#L12-L51
[installer]: https://github.com/codemonster-ru/annabel/blob/1849d8f3228d73031debc2e48d4a834d972a9d6e/applications/annabel-cms/app/Modules/Setup/Services/CmsInstaller.php#L82-L135
[jcs]: https://www.rfc-editor.org/rfc/rfc8785.html
[ed]: https://www.rfc-editor.org/rfc/rfc8032.html
[sodium]: https://www.php.net/manual/en/function.sodium-crypto-sign-verify-detached.php
