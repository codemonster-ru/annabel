# Stage 9 — запись приёмки

**Stage 9 CLOSED для квалифицированного локального профиля 3 декабря 2026 г.**
[ANN-007](extension-lifecycle-standard.md) — **Accepted**.
L01–L22 и L24–L26 — **PASS** в принятой области. L23 —
**ACCEPTED WITH OWNER EXCEPTION** для точного A8 и перечисленных 11 строк.
Все 11 технических абсолютных результатов остаются **FAIL**.
Семь ранее проваленных строк имеют отдельный PASS в controlled profile.
Исторические 18 FAIL и семь контролируемых PASS сохраняют свою область.
Решение владельца по L23 от 3 декабря 2026 г. сохраняет исходные числа,
неизвестную атрибуцию и область исключения.
[Матрица L01–L26](extension-lifecycle-regression-matrix.md) ·
[Решение и полные измерения](extension-lifecycle-performance-decision.md).

## Точная область

Repository `codemonster-ru/annabel`. Canonical main и HEAD ветки
`codex/stage-9-extension-lifecycle` — `3f4e151480c5260257ab6f11ad37e71fe3bd0164`.
Историческая база Draft и G1–G3 — `522cf78271b7e36283048b0a345c723560cb66e1`.
Stage 8 A/B SHA-256 `2318b0c7b9519976c733ab8750a107a69bc706bca83eefa260622a84ca451257`.
Stage 9 exact A8/B8 SHA-256 `2b43d209cccb61b81e95cd70c2ab9b19fdbd7a3e7eda24625e061ed01a828701`.
Published Database 2.3.0 source и dist `a654fe67a49e3989bc3c2f70cc22892978fe7c05`.

Решения по методике и L23 остаются отдельными от нормативной приёмки.
Первое утвердило
[методику ANN-003](asset-management-standard.md#performance-qualification-method)
с исходными бюджетами и историческими профилями. Второе приняло exact A8
в измеренных workload и deployment pins на Linux ARM64, 6 vCPU,
8 GiB configured RAM, 2 GiB swap, PHP-FPM 8.5.13, MySQL 8.4.13/InnoDB и
Nginx 1.28.3. Функциональные результаты сохраняют исходную локальную
область и подтверждённый перенос evidence A7/A4.

## Сохранённые функциональные доказательства

На изолированных Linux ARM64 стендах с PHP-FPM 8.5.13,
MySQL 8.4.13/InnoDB и HTTPS проверены:

- Переход Noticeboard 1.0.0→1.0.1 через два PHP-FPM pools, смена
  asset generation, registry и exact owner, сохранение Page и отдельная
  S1 активация под закрытым writer fence.
- Fieldnotes 1.1.1→1.1.2 с сохранением значений settings.
- FAQ v1→v2 на опубликованной, черновой и запланированной Pages.
  Отказ journal после Page CAS и продолжение из проверенных preimages
  без повторного увеличения ревизий.
- Recovery B после реальной частичной MySQL DDL, проверенное
  восстановление исходной пары, внешний incident export и controlled reopen.
- Recovery D после сбоя записи terminal status. Четыре подтверждённых
  HTTPS изменения сохранились при roll-forward с текущей БД.
- Protected readiness проверяет target PHP-FPM отдельно от обычного
  ingress. Операции проверяли отсутствие новых файлов пользовательской сессии.

Обычный ANN-006 update сохраняет отказ при enabled installed dependent.
Coordinated profile вступил в силу в квалифицированной локальной области
после принятия ANN-007 и завершения Stage 9. Требования к exact pins,
операторскому fence и отдельному S1 подтверждению сохраняются.
Форматы Module Author API и manifest schemas сохраняют исходную область.
[ANN-006 lifecycle](module-standard.md#data-resources-and-lifecycle).

## Остаточные ограничения

- **Производительность.** 11 исходных абсолютных FAIL остаются в решении,
  в том числе O7 within-version 0.599 мс при 0.500 мс. Пять realistic
  дельт A8 положительны. Наиболее заметные — cold authenticated Admin
  +2.197 мс (+4.10%) и post-readiness authenticated Admin +1.721 мс
  (+16.65%). Post-readiness 12.059 мс при 5.000 мс (+141.18%).
  Медиана paired delta +0.073 мс, причина хвоста UNRESOLVED. Причины всех
  11 превышений остаются открытыми. [Полная запись](extension-lifecycle-performance-decision.md).
- **Поддержка и evidence.** PHP source policy ≥8.2, effective A8 production
  lock floor ≥8.4.1 через Symfony EventDispatcher 8.2.0. Полный local A8
  runtime проверен на PHP-FPM 8.5.13. M01 **NOT TESTED** (native Safari,
  VoiceOver, NVDA, Windows Contrast), C01 **NOT TESTED** (commercial host,
  ingress и storage). D1/D2 **OPEN**, D4/D5 **CLOSED** в принятой области.
  [Technical Debt Register](technical-debt-register.md#stage-9-lifecycle-qualification).
- **Recovery и retention.** Процедуры retention, active pins и правила
  365/30/365 дней проверены с управляемым временем. Календарная
  эксплуатация retention квалифицируется отдельно. Локальный recovery
  сравнивает точную структуру и все строки таблиц с primary key.
  Views, routines, triggers, events, другие host/topology profiles и
  durability при потере питания требуют отдельной квалификации.
  Scoped read-only из Recovery D остаётся предусмотренной возможностью,
  которая не поддерживается текущим A8.
  [ANN-007, разделы 7 и 9.1](extension-lifecycle-standard.md#7-deactivation-uninstall-и-retention).
- **Границы переноса.** Исключение ограничено A8 и указанной локальной
  областью. Будущие Stage 10/11, другие CMS/runtime, capacity profiles или
  hosts и commercial deployment требуют своей применимой приёмки.
  [Условия исключения](extension-lifecycle-performance-decision.md#идентичность-и-профиль-исключения).

Принятая квалификация измерена на exact A8. Для отдельно собранных
финальных documentation-only архивов область квалификации сохраняется
при доказанном совпадении runtime, runtime metadata и всех относящихся
к измерениям deployment pins. SHA-256 финального архива записывается
отдельно от release identity измеренного A8. Исторический отчёт по
производительности относится к A8 и своему контрольному окружению.
