# Stage 10 G2. R03 и пакетный инструмент

3 декабря 2026 года владелец принял G1 в проверенной локальной области, утвердил R03 и разрешил реализацию G2. ANN‑008 и ANN‑009 сохраняют Draft 0.2. G2 подготавливает inert package candidate для дальнейшей операторской проверки.

## Утверждённый пакет

- Формат `annabel-extension-ustar/1`, media type `application/x-tar`. Первый regular file — JCS `package.json`, далее explicit `artifact` и записи в возрастающем порядке ASCII-байтов. Заголовок 512 байт, type `0` или `5`, modes 0644/0755 в wire, UID/GID 0 и mtime 946684800. Reader собирает каждый заголовок заново и сравнивает его с входными байтами. Нулевые padding, два конечных блока и EOF проверяются отдельно.
- Логический путь имеет сегменты 1–100 ASCII-байт и общий предел 240 байт. Запрещены traversal, aliases, ссылки, special files, case-fold collisions, архивы внутри пакета и внедоменные файлы. `.gitkeep` сохраняет одобренные пустые директории модуля или carrier при пустом содержимом файла. DOS-имена проверяются и перед расширением файла. [Microsoft Win32 file naming](https://learn.microsoft.com/en-us/windows/win32/fileio/naming-a-file)
- Для module/carrier действуют 512 entries, 12 levels, 16 MiB payload и 17 368 576 archive bytes. Для theme действуют 1024 entries, 12 levels, 64 MiB payload и 68 224 000 archive bytes. Component subtree ограничен 128 entries, 8 levels и 2 MiB внутри внешнего carrier. Wrapper ограничен 64 KiB, depth 16 и 2048 nodes. В count дерева входят файлы и явные директории под `artifact`. Локальная попытка резервирует до 144 MiB вместе с archive и tree. Для metadata действует отдельный cap 16 MiB. В POSIX-адаптере файловые резервы округляются вверх блоками по 4 KiB.
- Exact schema 1 exception применяется к двум утверждённым FAQ carriers через G1 wrapper validator. Изменение legacy tree или subtree нарушает соответствующий pin.

## Builder, reader и sealed candidate

`applications/codemonster-distribution/bin/publisher build <module|theme|component> <product-id> <absolute-author-tree> <private-output-dir> [component-subtree]` вызывает `PackageBuilder`. Авторский tree читается в отдельную operator-only копию. Builder валидирует доменные манифесты, повторно сверяет исходное дерево по содержимому и локальным идентичностям и публикует архив по SHA‑256. Результат включает exact wrapper, projection, archive/tree digests и отсортированный inventory. Для component аргумент subtree обязателен.

`PackageTarget` принимает exact JCS Target и независимо подтверждённый `targetRef`. Вызывающая сторона устанавливает доверие к этому pin. `PackageExtractor` сверяет длину и digest, изолирует intake и читает тот же открытый descriptor после его проверки. Поток дополнительно хешируется при parsing. `ArchiveReader` сверяет wrapper до записи извлечённого дерева. Затем data-only domain adapters сравнивают manifest identity, tree/subtree digests, owner pin, compatibility и requirements. PHP, Razor, providers, migrations и seeds читаются как данные.

Каталог staging должен принадлежать оператору, иметь режим 0700 и доверенные non-link parents. Каждый вызов получает собственную `.attempt-*` область. Файлы создаются exclusively. Перед публикацией проверяются exact bytes и режимы подготовленного дерева. Artifact получает 0500 на директории и 0400 на файлы, metadata 0400. Закрытая обёртка candidate сохраняет 0700 для атомарного перемещения между каталогами. Публикация идёт одним POSIX rename под локальным `flock`, в slot от product/version. Совпадающий pin проходит полную повторную сверку. Другие байты в занятом slot дают отказ. Обычная ошибка очищает только собственную попытку. Остановленный процесс может оставить закрытую попытку для операторской сверки. G2 подтверждает process interruption, а квалификация после потери питания остаётся открытой.

## Утверждённый transport profile для G3

Fixed peer ext-curl, заданные hostname/port и одобренный IP, `CURLOPT_RESOLVE`, TLS CA и hostname validation, проверка фактического peer. Connect 5 s. Metadata total 15 s, idle 5 s. Archive operation 300 s с retries/backoff, idle 30 s. Header total 16 KiB, line 8 KiB, до 64 fields. Logical chunks ≤64 KiB. Один download на установку, максимум два дополнительных transient retries. Temp disk 144 MiB для архива и 16 MiB для metadata. Redirects, proxy, cookie jar, auth forwarding, protocol fallback, Range и automatic decoding исключены из профиля.

G2 проверяет local intake, extraction и private staging. R04 остаётся входом для G3 participation, независимого anchor и контролируемого cutover/restore. Успешный G2 candidate не изменяет S3 или ANN‑004 admission, component enrollment, ANN‑007 и running CMS.
