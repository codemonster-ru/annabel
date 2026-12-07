# ANN-008 — Распространение расширений Annabel CMS

**Draft 0.2 · итоговая редакция к утверждению владельцем.** База нормативной сверки — `67a0b388609905a4a04cd4d1c89fab72b999fd4e`. Статус протокола `format:1` и номер проекта стандарта независимы. MUST и MUST NOT задают обязательные условия, SHOULD обозначает предпочтительное требование с документируемым отклонением, MAY обозначает разрешённый вариант. Базовое дерево исходного проекта CMS — `1849d8f3228d73031debc2e48d4a834d972a9d6e`. [Решения владельца](stage-10-completion.ru.md#решения-владельца) · [Запись G1](stage-10-g1.md) · [Запись G2](stage-10-g2.md)

## 1. Область и полномочия

В v1 MUST обслуживаться stable first-party products CodeMonster. Допустимы Modules, Themes и отдельно поставляемые Components через dedicated S3 carrier. Bundled modules, System theme и встроенные компоненты сохраняют trusted CMS release path. CMS self-update находится вне профиля. Obtain, select, download, admit и update — явные действия. MAY показываться любое подходящее non-preferred предложение. Запрещены automatic install, automatic dependency changes, generic downgrade и использование remote metadata для загрузки кода CMS.

TLS связывает соединение с настроенным шлюзом. Подпись подтверждает publisher и metadata, digest связывает их с байтами, ANN-009 вычисляет коммерческое право, S3/ANN-004 выполняет operator admission, ANN-007 даёт действительные transition/confirmation/readiness/recovery. Каждый шаг MUST сохранять эти отдельные полномочия и ANN-001–007, S1–S6, D4/D5 и Setup isolation. Читатели metadata, архивов и manifest MUST работать с данными без выполнения PHP/Razor, регистрации JS/CSS, Composer autoload и hooks. [ANN-004][ann4] · [ANN-005][ann5] · [ANN-006][ann6] · [ANN-007][ann7]

## 2. Идентичность

| Объект | Обязательное представление |
| --- | --- |
| Publisher и repository | `publisherId` и `repositoryId` — два независимо закреплённых ASCII сегмента 1–32 bytes формы `[a-z][a-z0-9]*(?:-[a-z0-9]+)*`. Полномочие закреплено в trust bundle. |
| Product | `productId` вида `<publisherId>/<slug>`, slug той же формы. Продукт закрепляет `(kind, id)` от первой публикации. Один внешний product на extension или dedicated carrier scope v1. |
| Extension | Закрытый объект `{kind,id,version,authorApi,manifestSchema,dataSchema}`. `kind` — `module`, `theme`, `component`. `id` сохраняет точные правила домена. `version` — stable X.Y.Z, каждая часть 0–999999999 без ведущих нулей. `authorApi` — 1. `manifestSchema` — 2 для module, 1 для theme/component. `dataSchema` — null для module/theme, для component это exact `instanceSchemaVersion` 1–2147483647. |
| Package | `package.format="annabel-extension-ustar/1"`. `archiveSha256` покрывает все байты контейнера. `treeSha256` равен действующему S3 или ANN-004 digest дерева из `artifact/`. В digest дерева входят относительные пути и SHA-256 содержимого либо `dir`, в существующем порядке и JSON encoding домена. |
| Component owner | `owner` равен null для module/theme. Для component объект `{id,version,manifestSchema,treeSha256,subtreePath,subtreeSha256}` связывает exact module-владельца и subtree. `owner.treeSha256 == package.treeSha256`. Subtree path и digest MUST совпасть при operator enrollment. |
| Release identity | `targetRef = SHA256(JCS(target))`. Пара productId/version неизменяема. Нельзя заменить bytes, wrapper, author projection, access, publishedAt или owner/subtree под старой версией. |
| Document / signature | Envelope ref покрывает exact JCS bytes всей оболочки. Counter+digest закрепляет версию документа. Signature содержит role-authorized `kid` и detached Ed25519. Смена leaf key может переподписать новый экземпляр catalogue, сохраняя bindings. |

Новые поставляемые modules и carriers MUST использовать Module Author API 1 schema 2. Legacy schema 1 сохраняется для S3 и для двух exact controlled reference carrier ниже. Root, legacy fixture scope и recipient profile закрепляются оператором, произвольный legacy carrier по этому исключению не принимается.

| Carrier и component | Exact carrier tree | Exact subtree `components/faq` |
| --- | --- | --- |
| `example/content-reference@1.0.0`, `example/faq@1.0.0`, schema 1 | `dfa8b0bc265a2b5509e31cbf9822a18756e3506e4f84ba6beebe87e6ffce813c` | `59b4b9c02872ee8421ce11cec4b6c072ca8ed50df4f9b3295cfc773cab8624d7` |
| `example/content-reference@1.1.0`, `example/faq@1.1.0`, schema 2 данных, schema 1 carrier | `94406c260e8442255284afb2b2f5254cbd379ddb9ce35cbf47d25150fc610e49` | `7b67482904e4b4ce6a1d3d41db1dbf5f0c80878885b571f01f5b755bc6a9f00e` |

Component сохраняет доменную author identity, а продукт поставляет целое дерево carrier. Административная запись компонента не заменяет existing enrollment/registry. Идентификатор carrier в локальной module-поверхности остаётся alias закреплённого product. Публикация этого идентификатора как самостоятельного Module target в том же каталоге отклоняется. [S3 operator workflow][s3] · [Канонический fixture v1][faq1] · [Канонический fixture v2][faq2]

## 3. Wire encoding и envelopes

1. Документы — UTF‑8 JSON без BOM, лишних bytes, невалидных scalar Unicode и повторных **декодированных** ключей. Object schemas закрыты. Unknown field, type или формат MUST отказать. При чтении wire до преобразования в PHP types числовые лексемы MUST совпасть с `0|[1-9][0-9]*` и быть в `0..9007199254740991`. Float, exponent, signs и numeric coercion запрещены. Для counters и thresholds минимум 1. Для nullable используют JSON null. Для списков уникальных IDs применяется указанный ASCII порядок. Значения времени строго `YYYY-MM-DDTHH:MM:SSZ`, без leap second и дробей, с проверкой реальной даты. Интервалы полуоткрытые.
2. Верификатор MUST применить ограничения размера, глубины, числа узлов и числовых лексем до преобразования данных. Раскодированное содержимое допускается к проверке полномочий после побайтного совпадения исходной оболочки с JCS по RFC 8785. В JSON пустой объект и пустой список различны. Сортировка JCS сравнивает UTF‑16 code units. ANN-004/005/006 и S3 tree digest сохраняют прежнюю сериализацию. [RFC 8785][jcs]
3. Закрытая оболочка `{signed,signatures}`. `signed` — объект с `type`, `format:1`, конкретным authority scope и обязательными полями вида документа. `signatures` — список объектов `{kid,sig}` в строгом ASCII порядке kid без повторов. Подпись покрывает ASCII `ANNABEL-SIGNED-v1`, затем один LF, затем JCS UTF‑8 bytes только `signed`. Key ровно 32 bytes, signature 64 bytes, wire base64url без padding с повторной проверкой canonical encoding. Kid — SHA-256 raw public key в lowercase hex. Все SHA-256 поля состоят ровно из 64 lowercase hex. Scope, type и роль сверяются с ожидаемыми до использования результата. Подпись MUST обрабатываться штатным Ed25519 PHP Sodium, без подмены алгоритма. [Ed25519][ed] · [PHP Sodium][sodium]
4. Ref `{sha256,bytes}`, где bytes — положительная точная длина. Для catalogue ref добавляется его `sequence`. Digest вычисляется по полной canonical оболочке. Signed envelope не может ссылаться на свою полную оболочку.
5. Reference пределы относятся ко всем checks одновременно. Envelope cap 64 КиБ root, 16 КиБ freshness, 4 МиБ catalogue. Depth ≤32, для package wrapper ≤16. Node budget включает каждое значение, объект, массив и имя члена. Caps — catalogue 262144, root 4096, freshness 1024, wrapper 2048 nodes. Property/string fields проверяются по схеме, cap общего string value 512 UTF‑8 bytes. Catalogue records ≤1000, включая tombstones. Root keys ≤16, signatures ≤6, root chain ≤32 принятых steps за один ручной вызов. Для каталога и freshness ровно одна leaf signature. Предельная геометрия пакетов определена в §6.

## 4. Root, ролевая подпись, freshness и floors

| `signed.type` | Обязательное дополнение к `{type,format,repositoryId,publisherId}` | Authority |
| --- | --- | --- |
| `distribution-root` | `rootVersion,epoch,issuedAt,expiresAt,keys,roles`. `keys` sorted list `{kid,publicKey,notBefore,notAfter}`. `roles` — object из `root,catalogue,freshness`, значение каждой `{kids,threshold}`. | Root offline 2 из 3 в reference. Role leaf имеет threshold 1 и 1–2 keys для планового перекрытия. Key MUST быть назначен одной роли в scope. |
| `distribution-catalogue` | `epoch,sequence,issuedAt,expiresAt,releases`. | Catalogue signing key отдельно от web. |
| `distribution-freshness` | `epoch,rootVersion,sequence,issuedAt,expiresAt,catalogue:{sequence,sha256,bytes}`. | Leaf freshness signer имеет право подписывать только опубликованный утверждённый каталог, согласно continuity journal. |

Оператор MUST независимо подтвердить первый root, текущий head и floor по защищённому каналу и закрепить issuer/repository/publisher scope. Первое закрепление проверяет SHA-256 и размер полных канонических байтов. Кандидат root из пакета или URL требует тех же подтверждений. Для каждой следующей `rootVersion+1` проверяются прежний и новый кворумы над одними байтами. Version увеличивается на один, epoch остаётся прежним или увеличивается на один по решению root. Истёкший прежний корень может подтвердить только путь к действующему корню, если соблюдены обе проверки кворума. Неполная цепочка сохраняет достигнутый floor и запрещает применять листья. При достижении 32 переходов цепочка завершается отдельным ручным вызовом с независимо подтверждённым head. Документ root MUST иметь `issuedAt < expiresAt`, запись ключа — `notBefore < notAfter`. Компрометация корневого кворума и утрата quorum требуют подтверждённой вне канала замены root. Оператор подтверждает сохранность withdrawal, version identities и continuity evidence.

В reference profile максимальный срок от `issuedAt` составляет 365 дней для distribution root, 30 дней для catalogue и 24 часа для freshness. День равен 86400 секундам. Freshness MUST указать текущие rootVersion/epoch, точный catalogue ref и срок окончания в пределах применимых сроков каталога, корня и ключей подписи. `catalogue.issuedAt <= freshness.issuedAt`. У catalogue MUST совпадать epoch, sequence, bytes и digest. Применяется самый ранний срок документа, trust authority и локальной policy. Плановое продление срока выпускает новый подписанный документ с увеличением counter. При неизвестном состоянии местных часов новые действия блокируются. Оператор подтверждает локальные часы, в том числе после исправления скачка вперёд. Расхождение больше 300 секунд назад относительно защищённого floor даёт отказ. В пределах этой границы решение использует максимум сохранённого floor и текущего времени. Предел будущего `issuedAt` в 300 секунд сохраняет строгую нижнюю границу действительности и исключительный `expiresAt`. Время читается из локального PSR Clock и проверяется снова перед мутацией.

На установке MUST сохраняться защищённые root version, epoch и high-water `(sequence, fullEnvelopeSha256)` для каждой metadata роли. Lower sequence отклоняется. Равный sequence требует того же envelope hash и актуальных интервалов. Обнаруженный действующий freshness повышает floor до получения catalogue и сохраняет обещанный ref. Обрыв получения каталога после такого повышения не позволяет использовать старый набор. Новый доверенный root закрепляется до использования подлежащих ему leaf documents. Пока история покрыта этим профилем, следующий каталог MUST повторять все уже проверенные immutable records. Клиент сверяет их targetRef, publishedAt и прежние tombstones. Пропущенная запись, подмена binding или возврат withdrawn в published означают conflict, даже при корректной подписи и большем sequence. Epoch changes MUST сохранять эти инварианты. После restore использовать независимо подтверждённый anchor и свежий набор. При неполной цепочке или потере максимального floor новые действия ожидают operator recovery. Сохраняются текущие локальные installed/active версии.

Офлайн-пакет даёт новые действия до самого раннего применимого срока доверия и прав. Подписанный freshness ограничен 24 часами с выпуска и действует при отсутствии известного отзыва. Офлайн-узел узнаёт о новом отзыве при доставке проверенного доказательства. Время жизни старого каталога ограничивает дополнительный риск при компрометации freshness signer. Withdrawals и key revoke, уже наблюдённые в действующей policy, MUST быть sticky до явно проверенного безопасного переиздания. [TUF specification][tuf]

## 5. Stable catalogue, projection и совместимость

`releases` — список `{target,status,withdrawnAt}`, подготовленный в ASCII порядке productId, затем ascending числовой версии. `status` принимает `published` или `withdrawn`. `withdrawnAt` null у published и дата в `[publishedAt, catalogue.issuedAt]` у withdrawn. Withdrawal — постоянная tombstone. Владелец каталога MUST сохранить историю, включая конфликтующие попытки публикации в evidence и все фактически опубликованные immutable records. При достижении cap сохраняется существующий каталог и отклоняется новый рекорд до принятия профиля вместимости.

| Поле `target` | Точный контракт |
| --- | --- |
| `repositoryId,publisherId,productId` | Идентичности из §2, namespace совпадает с envelope. |
| `extension`, `owner` | Закрытые объекты §2. Wire component scope требует owner, wrapper и доменный enrollment. |
| `package` | `{format,archiveSha256,archiveBytes,treeSha256}`. `archiveBytes` положителен и кратен 512. Caps §6. |
| `compatibility` | Закрытый объект `{module,theme,component}`, каждый элемент data object ниже или null. |
| `requires` | `{modules,capabilities,resources}`. `modules` — объект exact module ID → range, до 64 keys, в v1 допускаются только заявленные доменом. Capabilities и resources — unique ASCII lists, до 8 и 16 соответственно, с точным типом ID применимого домена. |
| `publishedAt` | UTC первого выпуска, фиксируется навсегда. `publishedAt <= catalogue.issuedAt`. Окно ANN-009 использует этот timestamp. |
| `access` | `free` или `entitlement`. Paid проверяет ANN-009 для того же `targetRef` и S2 installation. |

`compatibility.module` — `{cms,framework,php}` со строковыми диапазонами ANN-006. Для exact legacy carrier `framework` и `php` null, `cms` по S3. В `compatibility.theme` поле `cmsVersion` — интервал `{minInclusive,maxExclusive}` или null. В `compatibility.component` поле `cms` — интервал `{min,maxExclusive}` или null. Поле `uiRazor` обоих объектов содержит точную стабильную версию. Module заполняет только module, theme только theme, component — module и component. `requires` совпадает с доменными проекциями manifest, включая жёсткие зависимости owner. Доменные неявные требования, asset graph, capability existence и права dependents проверяются существующими контрактами автора. Извлечённый архив MUST точно совпасть с подписанными метаданными.

Для решения compatibility MUST отдельно проверить локальный qualified deployment record, как минимум CMS version, actual release pin, production locks и capabilities ANN-008/009, а затем author ranges и existing ANN-007 preflight. Canonical CMS config и published CMS tag используют `1.1.0` в разных exact releases. Равное значение поля версии не подтверждает наличие Stage 10. Установка/обновление другого exact target при сбое MUST NOT происходить автоматически. [CMS config][cmsconfig] · [Критерии L10.11 и L10.27](stage-10-acceptance-matrix.ru.md#локальные-критерии)

## 6. Пакет v1

### 6.1. Порядок и формат

Несжатый POSIX ustar, media type `application/x-tar`. Сначала regular `package.json`, затем type `5` directory `artifact`, затем entries внутри `artifact` в ascending ASCII byte order без префикса для сортировки (одинаковый префикс исходного пути добавляется при записи). Явно объявляются все каталоги, включая пустые. В header directory name записывается **без** завершающего `/`. Regular file type byte — ASCII `0`. Header всегда 512 bytes.

Wrapper `package.json` — JCS `{format:1,productId,extension,treeSha256,owner}`. Значения product/extension/tree/owner MUST точно совпасть с target. Wrapper исключён из tree digest, входит в archive digest. Cap wrapper 64 КиБ, depth ≤16. Wrapper не может ссылаться на собственный archive hash.

| Поле заголовка | Смещение и канонические байты |
| --- | --- |
| name | 0, ширина 100, ASCII с NUL padding. При длине полного имени ≤100 prefix пуст. Иначе выбирается последняя разделяющая черта, при которой prefix ≤155, suffix 1–100. |
| mode, uid, gid | 100/108/116, ширина 8. Mode 0644 для file, 0755 для dir, uid/gid ноль. |
| size, mtime | 124/136, ширина 12. Actual file length, ноль для dir. mtime 946684800 UTC. |
| checksum, type, linkname | 148 (8), 156 (1), 157 (100). У checksum шесть octal digits, NUL и space. Сумма unsigned bytes 512-байтового header с восемью space вместо поля. Linkname полностью NUL. |
| magic, version, uname, gname | 257 (6), 263 (2), 265/297 (32). `ustar` + NUL, `00`, оба имени заполнены NUL. |
| device, prefix и pad | Device major/minor 329/337, ширина 8, число 0. Prefix 345 (155) NUL-padded. Остаток 500–511 NUL. |

Числовые поля, кроме checksum, используют ASCII octal с leading zeros и final NUL. File data следуют после header, padding до кратности 512 — нулевые bytes. Завершение ровно два нулевых блока по 512 и EOF. PAX/GNU headers, private flags, GNU long names, sparse records, extra blocking padding, archive compression и nested archives не допускаются. Векторы фиксируют профиль header и не требуют, чтобы стандартный tar по умолчанию выдавал именно эти bytes. [Python ustar][pyustar] · [Пакетные векторы](../../applications/annabel-cms/tests/Unit/Support/Distribution/Package/PackageGoldenTest.php)

### 6.2. Пути, файлы и security limits

- Логический путь от `artifact` состоит из ASCII segments 1–100 bytes, до 240 bytes суммарно и обычных разделителей `/`. Сегмент `[A-Za-z0-9][A-Za-z0-9_.-]*`. Допустимый file `.gitkeep` — локальное исключение только в module/carrier при соответствующем author contract. Dot/dot-dot, leading slash, UNC/drive prefixes, backslash, trailing dot, DOS device names с суффиксами, controls, escapes, Unicode aliases, пустые segments запрещены. Префикс `artifact/` считается при кодировании header name и сохраняется в одной canonical форме. Имена не исправляются.
- Каждый родитель входит в поток отдельной directory record до дочерних paths. Same-name, ASCII case-fold collisions, типовой конфликт file/dir, links, special files, device attrs и неожиданные записи MUST быть отклонены. Список entries и коллизии проверяются до появления published tree. Целевой staging не следует символьным ссылкам и отделён от FPM/autoload/Public.
- **Module/carrier.** `module.json`, объявленные source PHP, views `.razor.php`, разрешённые migrations/seeds PHP, JSON locales/manifest/settings descriptors и resources, которые допускают ANN-003/006 в объявленных путях. **Theme.** `theme.json`, объявленные Razor views и JSON metadata, штатные validated preview, CSS, JS/MJS, PNG/WebP/JPEG/GIF/ICO и WOFF2 в допустимом author layout. **Component subtree.** `component.json`, declared Razor и bounded JSON locales/metadata. Остальные assets принадлежат carrier. Инертный `README.md`, `LICENSE` или `LICENSE.txt` MAY быть в корне. Допуск определяется также domain validator, а точный suffix не выдаёт permission произвольному пути. Vendor/node_modules, секреты, VCS, env, server config, nested archives, произвольные binaries и extension-owned Admin JS/CSS запрещены.
- Module/carrier ≤512 entries, ≤12 logical levels, ≤16 МиБ суммарного file payload. Theme ≤1024, ≤12, ≤64 МиБ, с исходными ≤256 Razor и ≤256 КиБ на Razor file, image/manifests/asset caps сохраняются. Component subtree ≤128, ≤8, ≤2 МиБ и сохраняет manifest/template limits ANN-005. Entry count включает files и dirs, исключая wrapper/artifact root. Там, где домен строже, применяется меньшее значение.
- Для внешнего дерева с максимумом `N` entries и `B` bytes полный `archiveBytes` MUST быть ≤ `B+65536+512*(N+2)+511*(N+1)+1024` с округлением вниз до кратности 512. Reference max carrier/module 17 368 576 bytes, theme 68 224 000 bytes. Transport identity encoding и отсутствие decompression задают ratio 1:1 file body. Проверки header/padding/EOF, actual counts, bytes, total и file quotas выполняются при чтении.

### 6.3. Builder и safe extraction

Builder MUST получить exact clean author tree, доказать повторную проверку доменного manifest и digest, сформировать закрытый wrapper и детерминированные headers. Independent builds сравниваются по всем байтам, exact digests и inventory. В output не включаются credentials, test private keys, live data или deployment instance config.

Потребитель MUST принять сеть только в закрытый temp file с bounded size и проверить signed metadata и SHA-256 архива до extraction. Parser читает полный заголовок, проверяет canonical re-encoding, длину/тип/порядок/иерархию и квоты до записи. Writes идут по verified non-link parents и exclusive file creation. Архивные права и владельцы не переносятся в рабочую ФС. При любой ошибке попытка остаётся неeligible и очищается операторской процедурой. При успехе сверяются wrapper, complete extracted tree SHA, component subtree, actual author manifests и compatibility projection. Sealed result публикуется атомарно внутри private staging. Оператор перепроверяет защищённую копию перед admission. [ArtifactIntegrity][artifact] · [Theme rules][ann4] · [ComponentManifest][component]

## 7. HTTP, ручной выбор и отзыв

| Операция | Exact path и response |
| --- | --- |
| Fetch next root | `GET /v1/roots/{rootVersion}` → canonical signed root, 404 завершает проверку следующей версии при валидном доверии. |
| Fetch freshness | `GET /v1/freshness` → canonical signed freshness. |
| Fetch catalogue | `GET /v1/catalogues/sha256/{digest}` → точный каталог по ref. Запрещена подмена другим digest или пустым каталогом при сбое. |
| Fetch archive | `GET /v1/artifacts/sha256/{archiveSha256}` → только exact immutable body. Paid auth header сообщает scoped grant ANN-009. Шлюз revalidates current published target и active generation для каждого запроса. |

JSON body `application/json`, archive `application/x-tar`. Reference-клиент использует fixed-peer ext-curl с утверждёнными host/port, CA и IP до соединения, проверяет TLS, имя и фактический IP после соединения. Успешный HTTP/1.1 ответ требует точного `Content-Length` и ожидаемого media type. Запрещены redirects, proxy, cookies, forwarding credentials, protocol/origin fallback, Range, content/transfer encoding и автоматическое декодирование. Сохраняются утверждённые пределы соединения, заголовков, тела, временного хранилища и monotonic idle/total deadlines. Для архива повторяется только выбранный exact target при временном отказе `429`, `5xx` или классифицированном transport transient. Передача после частичного тела начинается заново. Один архивный вызов имеет общий предел 300 секунд с учётом повторов и пауз, idle 30 секунд и до двух дополнительных попыток. Для metadata действуют 15 секунд и idle 5 секунд на запрос. Reference refresh ограничен 120 секундами, 37 запросами, 32 переходами root и двумя дополнительными временными повторами на всю операцию. [libcurl security][curlsec] · [Утверждённый транспортный профиль](stage-10-g2.md#утверждённый-transport-profile-для-g3)

Local check читает latest **проверенный** catalogue, выдаёт статус и сохраняет last-success, deadline и причины недоступности. Оператор выбирает exact `productId,targetRef,archiveSha256,treeSha256` и component owner/subtree. Новый metadata check заново оценивает этот же target. Свежий новый choice требует положительной проверки entitlement, если target paid. Cache MAY только оптимизировать чтение exact bytes внутри verified expiry. Stale view MAY показываться read-only с причиной. Scheduled refresh отложен.

Withdrawal MUST сохранить tombstone, закрыть новые grants и новые online GET, даже если original bytes остаются физически неизменными. Gateway MUST держать paid storage приватным и вернуть `Cache-Control: private, no-store`. Free caches видят текущее право выдачи через gateway. После проверенного отзыва untouched candidate блокируется для новых admission/install/update/activate. Running artifact оценивается оператором по S3/ANN-007, под fence при security incident. Часть ранее переданных bytes не отзывается.

Операторский `BUNDLE` содержит применимые преемники `root-<VERSION>.json` для Distribution, `freshness.json` и `catalogue.json`. Для импорта одного exact target к ним добавляется `archive.tar`. Операторский `bin/distribution accept-bundle PROFILE BUNDLE` сверяет метаданные. При изменении freshness оператор завершает проверку цепочки и закрепляет новое поколение через `bin/distribution participation-publish PROFILE EXPECTED_GENERATION` до handoff. Команды `import-free` и `import-paid` принимают `PROFILE BUNDLE PRODUCT_ID TARGET_REF` и сверяют выбранный target с принятой policy. Допуск S3/ANN-004 выполняется по своему контракту после handoff.

Для Paid локальный оператор отдельно подготавливает защищённую проекцию licensing по ANN-009. `import-paid` сверяет действительные права для этого S2, exact target и действия. Подписанные licensing root, activation frame и status устанавливаются отдельными командами ANN-009. Для всех доказательств действуют прежние проверки канонических байтов, floors, сроков и scope. Архив остаётся инертным до прохождения всей цепочки. Незавершённая мутация восстанавливается по ANN-007. [ANN-009][ann9] · [CLI Distribution][distributioncli]

## 8. Admission, участие и точная мутация

Первичное подключение MUST использовать одну связанную операцию lifecycle. Доверенный оператор закрывает writer fence командой `bin/lifecycle fence-close OPERATION_ID` и получает `bin/distribution participation-plan PROFILE OPERATION_ID` на подтверждённой S2. План фиксирует release, asset generation, component registry, начальную policy и отпечаток MySQL. Для копии исходного состояния оператор проверяет восстановление отдельно и привязывает точные приватные файлы командой `bin/lifecycle bind-recovery OPERATION_ID PLAN_FINGERPRINT PRIVATE_CHECKPOINT PRIVATE_BACKUP`. Checkpoint связывает `operation`, `fingerprint`, `backup_sha256`, `database_state` и подтверждения `writers_stopped:true`, `restore_checked:true`. Команда `bin/distribution participation-provision PROFILE OPERATION_ID PRIVATE_CHECKPOINT PRIVATE_BACKUP` сверяет оператора, fence, копию и исходное состояние. Публикация первого поколения проходит с durable intent и записями lifecycle об акторе и результате. Прежняя форма `participation-provision PROFILE` отклоняется.

Оператор получает Public 200, Admin 200 и Setup 404 через защищённый readiness-канал той же операции и подтверждает обычный Public 503 при закрытом fence. Команда `bin/distribution participation-finish PROFILE OPERATION_ID PRIVATE_READINESS_RECEIPT [CA]` сверяет связанную квитанцию, policy и anchor, готовность theme, registry, активное поколение и точные статические файлы по HTTPS. Запись об авторизации открытия предшествует открытию fence. Отдельная запись фиксирует наблюдение открытия. После прерывания применим повтор с теми же приватными входами и связанной операцией. Если fence уже открыт с подтверждённой авторизацией, повтор может завершить наблюдение открытия. После завершения оператор принимает каталог и вызывает `bin/distribution participation-publish PROFILE 1` для первого обновления. [Процедуры lifecycle](extension-lifecycle-recovery.md) · [CLI lifecycle][lifecyclecli]

Protected participation authority закрепляется отдельным deployment operator до первой новой квалифицированной мутации. Полностью подтверждённый scoped набор MUST охватывать canonical domain IDs и все carrier aliases. Он хранит product/target mapping, exact S2 binding, floor и receipt, служит только policy lookup. Для known governed ID неизвестный exact tuple или отсутствующий evidence приводит к отказу. Тот же ID, поданный через локальный handle или бывший legacy CLI, остаётся в этом scope. Когда полнота и актуальность coverage подтверждены, независимый local ID вне области продолжает штатный путь S3/ANN-004. Потеря режима, anchor или snapshot запрещает новые mutating admission/install/update/enable/select в участвующей установке до reconcile. Public и Setup не читают participation state.

На защищённом handoff оператор revalidates file bytes и имеющиеся правила ANN-008/009, закрепляет receipt и применяет existing admission. Новые admit/adopt, prepared carrier enrollment/assets и theme switch MUST отсечь обходы на прямых CLI и прежних Admin entry points. `ModuleOperationLock`, writer fence, S1 current actor и `OperationPlan` fingerprint сохраняются. План фиксирует exact policy generation, receipt hash и deadline. Apply повторно сверяет их под lock до первой доверенной мутации. При истечении до начала, конфликте, удалении карты или stale restore требуется reconcile/preflight. Класс ошибки безопасен для показа оператору. Failure semantics не подменяют справочный результат уже записанной exact операции.

Успешные preview, binding, admission и наличие journal intent сами по себе не считаются началом trusted mutation. После подтверждённой domain mutation или неоднозначного in-flight шага, зафиксированного по ANN-007, завершение или recovery возможны для того же exact intent по существующему ANN-007, включая штатные security/history guards. Freshness или entitlement outage не должны препятствовать recovery. О наблюдённом security withdrawal оператор узнаёт под fence до следующего необратимого шага. Disable/uninstall и аварийные меры для защиты данных действуют и при отсутствии нового коммерческого права, с existing reference guards. Доказательства восстановления не превращаются в разрешение на новое применение. [ANN-007][ann7] · [Процедуры восстановления](extension-lifecycle-recovery.md)

## 9. Ошибки, соответствие и примеры

| Случай | Результат |
| --- | --- |
| Unknown root/key/scope, expired metadata, invalid signature или replay | Новое действие отказано. Сохраняется highest verified floor. Старая активная версия продолжает работу по доменному контракту. |
| Wrong package, bounds, truncation, duplicate entry | Неполная попытка изолируется. Protected admission и lifecycle state остаются в последнем согласованном состоянии. |
| Withdrawal, entitlement denied, policy unknown или несовместимость | Отказ для точного target с bounded reason, без переключения на другой release. |
| Service failure, потеря floor или изменение состава evidence до apply | Восстановление protected authority или повторный preflight. Exact recovery незавершённой операции остаётся в ANN-007. |

1. Free `example/minimal@1.0.0` публикуется immutable. Ручная проверка закрепляет выбранный target. Оператор скачивает exact archive, сверяет SHA-256 контейнера и дерева, затем выполняет S3 admission и отдельно exact install/enable по S1/ANN-007.
2. Установка выбирает `northstar/noticeboard@1.0.1` при доступной более новой fixture версии. Предварительно проверяются paid права на выбранную версию. Notice-reader проверяется existing hard dependency guards. После допуска обновление оставляет модуль disabled до штатного enable. Отозванная версия сохраняется как tombstone. Автоматическая подстановка версии запрещена.
3. Офлайн FAQ использует свежий signed export, exact carrier bind и ANN-009 evidence. Operator admits carrier, проверяет paired registry/assets. Сбой после принятой мутации решается exact recovery ANN-007, сохраняя Page CAS revisions, owned data и migration/audit history.
4. Fieldnotes переключается через штатный theme plan. Withdrawn release остаётся в истории каталога. Незавершённая попытка без мутации останавливается, active theme рассматривает оператор с действующими guards.

Инженерная приёмка MUST проверять применимые L10/M10 на точных CMS и Distribution Server в воспроизводимом изолированном профиле с учётом анализа влияния. Обязательны golden vectors, воспроизводимость, фактические транспортные пределы, фазовые ресурсные бюджеты, trust rotation, terminal recovery и совместимость с ANN-001–007, S1–S6, D4/D5. PHP source support ≥8.2 проверяется отдельно от фактического минимума production lock и обязательных расширений. Нормативные пределы и правила доверия действуют для тестовых ключей и синтетических лицензий. Для квалификации R06 фиксируются точные входы, окно наблюдения и вывод по каждому применимому пределу, включая полный Admin W7 и I/O управляемых ресурсов W9. Для каждого сценария в матрице сохраняется фактический статус. Редакцию утверждает владелец. [Матрица](stage-10-acceptance-matrix.ru.md) · [Повторная квалификация](stage-10-completion.ru.md#политика-повторной-квалификации)

### Геометрия Admin W7

В v1 различные опубликованные идентичности Component имеют различные закреплённые product и dedicated carrier ID. Несколько выпусков одного Component сохраняют его product и carrier. Эта связь проверяется при приёме подписанного каталога.

В квалификации `maxOwners` задаёт число различных локально включённых внешних carrier во всём активном registry одной подтверждённой S2. Подсчёт MUST подтвердить для каждого владельца включённое состояние, exact S3 version/tree pins и связь с Component target. Несогласованная привязка считается ошибкой конфигурации. Повторные записи с тем же точным владельцем считаются один раз. Подготовленные и только опубликованные carrier относятся к отдельным осям допуска и каталога. Эта единица измеряет работу по разрешению активных компонентов. Норматив не вводит нового ограничения на установку или публикацию.

Совмещённая предельная конфигурация включает 200 различных Component, 100 Module, 30 Theme, историю, пять активных локальных carrier и действующие проверки owner/delegated. Масштаб допущенного S3 inventory проверяется отдельно. Серия глубины истории задаёт 200 exact release pins у пяти carrier, до 40 выпусков на carrier. Запись измерений MUST закрепить профиль и точные входы, отделить тёплую первую страницу, точный выбор, replacement worker и холодный старт. Сохраняются утверждённые пороги, включая 1 200 файловых операций для тёплой первой страницы предельной серии W7. Наблюдения на прежней несовместимой геометрии и отдельные диагностические результаты сохраняют исходные статусы. [Инженерная матрица](stage-10-engineering-acceptance.ru.md)

### Защищённое хранение W9

Reference W9 использует отдельное S3-дерево и поколение assets. Operator CLI имеет полномочия записи, непривилегированный PHP-FPM использует read-only mounts, edge выдаёт exact поколение. При ordinary HTML действуют scope slice, сетевые и I/O требования ANN-003. Runtime проверяет полное текущее S3-дерево до загрузки optional PHP. В принятых пробах PHP-FPM прочитал ноль байт опубликованных тел. Чтения исходного CSS во время SHA-256 S3 остаются зафиксированным FAIL условия ANN-003 для измеренного профиля. Границу возможного исключения определяет отдельное решение владельца с фактическими прогонами. [Инженерная матрица](stage-10-engineering-acceptance.ru.md) · [ANN-003](asset-management-standard.md)

Перед коммерческим вводом MUST быть приняты C10.01–C10.05, включая фактический хост, TLS и storage, custody, восстановление, эксплуатационные обязательства и приёмку точного выпуска. Это отложенная задача. Draft 0.2 сохраняется до отдельной нормативной приёмки. Новая несовместимая wire grammar, trust representation или resource semantics требуют новой явной версии, с сохранением immutable release bindings и floor при миграции.

В области G7-A подтверждены воспроизводимость подписанных пакетов трёх видов и совместимость утверждённой цепочки обновления. В связанном изолированном профиле подтверждённая S2 загрузила по HTTPS точный Paid-архив, проверила подписанное дерево и допустила его по S3. Фазовая проверка W5 прошла на 18 закреплённых входах. Исторический Revision 2 сохраняет нулевой зачёт. [Фазовая квалификация](stage-10-completion.ru.md#компактная-квалификация-r06)

Состояние квалификации и область подтверждённых сценариев отражены в [контрольной точке Stage 10](stage-10-checkpoint.ru.md) и [матрице критериев](stage-10-acceptance-matrix.ru.md).

[ann9]: ANN-009-Licensing-Standard-Draft-0.2.ru.md
[distributioncli]: ../../applications/annabel-cms/bin/distribution
[lifecyclecli]: ../../applications/annabel-cms/bin/lifecycle
[ann4]: https://github.com/codemonster-ru/annabel/blob/1849d8f3228d73031debc2e48d4a834d972a9d6e/docs/cms/theme-standard.md
[ann5]: https://github.com/codemonster-ru/annabel/blob/1849d8f3228d73031debc2e48d4a834d972a9d6e/docs/cms/component-standard.md
[ann6]: https://github.com/codemonster-ru/annabel/blob/1849d8f3228d73031debc2e48d4a834d972a9d6e/docs/cms/module-standard.md
[ann7]: https://github.com/codemonster-ru/annabel/blob/1849d8f3228d73031debc2e48d4a834d972a9d6e/docs/cms/extension-lifecycle-standard.md
[s3]: https://github.com/codemonster-ru/annabel/blob/1849d8f3228d73031debc2e48d4a834d972a9d6e/docs/cms/module-admission.md#L56-L175
[cmsconfig]: https://github.com/codemonster-ru/annabel/blob/1849d8f3228d73031debc2e48d4a834d972a9d6e/applications/annabel-cms/config/cms.php#L3-L18
[faq1]: https://github.com/codemonster-ru/annabel/blob/1849d8f3228d73031debc2e48d4a834d972a9d6e/applications/annabel-cms/tests/fixtures/modules/content-reference/module.json
[faq2]: https://github.com/codemonster-ru/annabel/blob/1849d8f3228d73031debc2e48d4a834d972a9d6e/applications/annabel-cms/tests/fixtures/component-upgrades/content-reference-v2/module.json
[artifact]: https://github.com/codemonster-ru/annabel/blob/1849d8f3228d73031debc2e48d4a834d972a9d6e/applications/annabel-cms/app/Modules/Core/ArtifactIntegrity.php#L34-L118
[component]: https://github.com/codemonster-ru/annabel/blob/1849d8f3228d73031debc2e48d4a834d972a9d6e/applications/annabel-cms/app/Support/Components/ComponentManifest.php#L23-L73
[jcs]: https://www.rfc-editor.org/rfc/rfc8785.html
[ed]: https://www.rfc-editor.org/rfc/rfc8032.html
[sodium]: https://www.php.net/manual/en/function.sodium-crypto-sign-verify-detached.php
[tuf]: https://theupdateframework.github.io/specification/v1.0.36/
[pyustar]: https://docs.python.org/3/library/tarfile.html#supported-tar-formats
[curlsec]: https://curl.se/libcurl/security.html
