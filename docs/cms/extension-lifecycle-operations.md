# Операции с расширениями Stage 9

Профиль квалификации и границы текущей реализации указаны в
[Stage 9 Acceptance Record](extension-lifecycle-acceptance.md).
Применяется принятый локальный профиль [ANN-007](extension-lifecycle-standard.md)
и действующие контракты S3, ANN-003, ANN-004, ANN-005 и ANN-006.
Применять процедуру сначала на изолированной локальной установке.

## Развёртывание

Deployment operator задаёт `CMS_EXTENSION_LIFECYCLE_DIR` как абсолютный
защищённый каталог одной установки, общий для обоих release roots.
Файл `operation.lock` создаётся как обычный файл с одной ссылкой и
доступом FPM на чтение. Файл `writers` содержит `open` и перевод строки
при первичном вводе в работу. Оператор защищает оба файла, их родителей,
release roots и конфигурацию от effective writes под FPM UID. Оператор
устанавливает `CMS_EXTENSION_RELEASE_SHA256` как хэш принятого точного
runtime release. Для квалифицированного documentation-only пакета оператор
отдельно сверяет checksum архива и доказательство идентичности A8 runtime.
Для сохранения области L23 используются те же подтверждённые deployment
pins, включая release identity фактически измеренного A8. Старые workers и CLI writers, которые используют прежний
lock path, полностью останавливаются до смены области блокировки.

Сохраняются ограничения S1–S6 и изоляция Setup. Базовый профиль использует
совпадающие asset generation, theme selection, component registry и S2
installation receipt. Координатор требует точные local S3 admission и
protected deployment pins.

## Примеры

1. **Точные enable, disable и uninstall.** Администратор получает preview
   из `GET /admin/settings/modules/data/{id}/plan?action=enable`.
   POST существующего действия передаёт поле `confirmation` из
   preview и штатный CSRF token. Включение с сохранёнными grants
   также требует явного согласия. Повтор POST возвращает прежний outcome.
   Статус доступен уполномоченному актору в
   `GET /admin/settings/modules/data/operations/{id}`.
2. **Обновление с неизменными deploy pins.** Допустить обе точные версии по S3.
   Получить preview с `action=update&artifact_digest={digest}`.
   Оператор вызывает `php bin/lifecycle fence-close OPERATION_ID`,
   подтверждает drain всех внешних writers и проверяет matching recovery set.
   Команда `php bin/lifecycle bind-recovery OPERATION_ID PLAN_FINGERPRINT PRIVATE_CHECKPOINT_MANIFEST PRIVATE_BACKUP`
   сверяет файлы и закрепляет операторскую проверку backup. Permanent superadministrator с действующей S1 authority и recent
   confirmation отправляет confirmation плана и artifact digest в update. Новый модуль
   установлен disabled. Оператор проверяет readiness на изолированном
   GET-only пути FPM под write fence и выполняет
   `php bin/lifecycle finish OPERATION_ID PRIVATE_READINESS_RECEIPT`.
   Наблюдённое открытие и terminal status доступны по ID. Enable проходит
   отдельное подтверждение.
3. **Выбор темы в существующем поколении.** Permanent superadministrator
   получает `GET /admin/settings/themes/activation-plan` для id, version,
   digest и generation. Затем отправляет confirmation вместе с текущими
   revisions в существующее действие `POST /admin/settings/themes/activate`.
   Same-generation snapshot, selection и S1 audit фиксируются с journal outcome.
   Для смены поколений применяются отдельные deployment procedures.

Приватное подтверждение readiness подготавливает оператор из результатов
фактических проб с текущими deployment pins и отсутствием пользовательских
cookies. `ANNABEL_LIFECYCLE_READINESS` передаётся как protected FastCGI
parameter только из отдельно ограждённого operator probe ingress.
Для обычного публичного ingress этот параметр отсутствует. В локальных
пробах сверяются Public 200, Admin sign-in 200 и Setup 404.
[Восстановление](extension-lifecycle-recovery.md) описывает проверку перед
возобновлением записи.

## Проверка резервной копии MySQL

До закрытия writer fence подготовьте отдельную пустую базу для
контрольного восстановления и проверьте доступ оператора. Подготовка
проверочной среды может выполняться параллельно с preview. Фактическая
копия для операции относится к остановленному источнику.

1. После закрытия fence и остановки всех внешних writers подготовьте
   полный снимок структуры и данных. Используйте подтверждённый для
   этой схемы формат backup и зафиксируйте его SHA-256.
2. Восстановите эти же байты в отдельную базу. Под закрытым fence
   сравните точную структуру и все строки с primary key между исходной
   и восстановленной БД. Сохраняйте подтверждение независимого
   восстановления и проверенной связи с обеими БД.
3. Передайте ту же копию и её квитанцию в `bind-recovery`. Выполните
   `capture-restore-source` до первой мутации. При расхождении
   структуры, данных, SHA-256 или deployment pins сохраните закрытый
   fence и примените соответствующий сценарий восстановления.

Если формат логического экспорта требует преобразования DDL, проверяйте
формат на конкретной версии MySQL и сохраняйте строки данных. Связывайте
с планом только воспроизведённую копию с совпадающим нативным отпечатком.
Для неподдерживаемой схемы действует процедура восстановления.

Для замера фиксируйте отдельно подготовку копии, окно закрытого fence,
защищённую readiness и ответы обычных Public/Admin маршрутов. Повторный
прогон использует свой подтверждённый снимок и квитанцию.

## Переход между двумя release trees

Для ordinary update enabled installed dependent блокирует обновление.
Принятый coordinated profile допускает совместимого сохранённого consumer
только при exact identity и eligibility для обоих owner tuples, закрытом
writer fence и отдельной активации target owner до readiness.

Подготовьте target изолированно. Допустите exact S3 artifact, соберите
asset generation и registry по ANN-003/005. В target должны присутствовать
production bytes, защищённые pins, собственные приватные FPM cache
каталоги и тот же S2 receipt. Проверяйте статические файлы на целевом
HTTPS origin. Храните manifest и matching backup в операторской области.

1. Запустите в staged target `php bin/lifecycle stage-transition PRIVATE_MANIFEST [CA]`.
   Для FAQ используйте `stage-faq-transition PRIVATE_MANIFEST SOURCE_RELEASE [CA]`.
   Source и target должны быть разными защищёнными каталогами в одном
   операторском родителе. Сохраните возвращённый digest.
2. Передайте digest в exact preview, закройте writers через
   `fence-close`, проверьте drain и matching backup. Выполните
   `bind-recovery`, затем
   `bind-transition OPERATION_ID PLAN_FINGERPRINT MANIFEST_DIGEST`.
3. Permanent superadministrator с действующей S1 authority и recent
   confirmation подтверждает exact install/update в operator maintenance.
   Journal обязан показать
   `schema_installed_disabled`. Переключите защищённый dispatch на
   target под закрытым fence. Для FAQ сначала выполните
   `transform-transition-faq OPERATION_ID REVISION SOURCE_RELEASE`.
   Перед повторным CAS команда сверяет preimages и текущие документы.
4. На target выполните `verify-transition-assets OPERATION_ID REVISION [CA]`,
   затем `reconcile-transition-theme OPERATION_ID REVISION`. Каждый
   вызов использует текущую ревизию. Для disabled итогового состояния
   используйте `verify-transition-disabled-owner`. Для referenced owner
   и owner с включённым потребителем администратор отдельно подтверждает
   включение в Modules. При несовместимом target staging отклонит переход.
5. Сверьте target FPM, asset generation, registry, exact owner, Page
   documents и Setup closure через защищённые HTTPS пробы. Передайте
   операторский результат в
   `finish-transition OPERATION_ID REVISION PRIVATE_READINESS_RECEIPT [CA]`.
   При неоднозначном reopen продолжайте по профилю D.

Пробы GET получают `ANNABEL_LIFECYCLE_READINESS` из отдельного
защищённого FastCGI маршрута. Они используют временную сессию в памяти
и возвращают ID и release identity. Для повторной аутентификации S1
защищённый management ingress может передать
`ANNABEL_LIFECYCLE_CONFIRMATION` на login или confirm-password только
для связанного target перед отдельной активацией. Публичный ingress
не передаёт эти два параметра.

Обычные CLI-записи в admission, assets, theme selection и registry
отказывают при закрытом fence. FAQ dry-run доступен для проверки.
Самостоятельный скрипт оставляет apply/restore прежнему операторскому
профилю. В настроенном lifecycle-профиле запись выполняет
operation-specific команда с exact operation ID. Экстренный ANN-003
withdrawal сохраняет отдельное операторское подтверждение.
