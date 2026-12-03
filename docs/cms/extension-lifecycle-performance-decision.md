# Stage 9 — решение владельца по производительности A8

**Решение владельца от 3 декабря 2026 г. L23 ACCEPTED WITH OWNER EXCEPTION.**
Владелец отдельно утвердил методику [ANN-003](asset-management-standard.md#performance-qualification-method)
и принял измеренный остаточный риск точного A8 в указанной локальной области.
Одиннадцать численных результатов остаются абсолютными **FAIL**. Порог каждой
строки сохранён. Локальная приёмка 25 остальных обязательных критериев
сохраняет силу. Stage 9 остаётся открытым для отдельного нормативного review,
ANN-007 сохраняет Draft 0.3. [Запись приёмки](extension-lifecycle-acceptance.md).

## Идентичность и профиль исключения

Репозиторий `codemonster-ru/annabel`, canonical main `3f4e151480c5260257ab6f11ad37e71fe3bd0164`,
ветка `codex/stage-9-extension-lifecycle`. SHA-256 ранее принятого Stage 8 A/B —
`2318b0c7b9519976c733ab8750a107a69bc706bca83eefa260622a84ca451257`. SHA-256 точного Stage 9 A8/B8 —
`2b43d209cccb61b81e95cd70c2ab9b19fdbd7a3e7eda24625e061ed01a828701`. Production Database `2.3.0/a654fe67a49e3989bc3c2f70cc22892978fe7c05`
(source и dist).

Выделенный локальный Linux ARM64 QA, 6 vCPU, 8 GiB configured RAM, 2 GiB swap,
PHP-FPM 8.5.13, MySQL 8.4.13/InnoDB и Nginx 1.28.3. Один изолированный
Compose project с собственными томами, отдельными A/D schemas, штатным
PHP-FPM и reuse HTTPS. OPcache 128 MiB / 10000 entries, protection 2 s,
timestamps off, optimizer `0x7FFEBFFF`, preload отсутствует. Effective
VM RAM 8 320 028 672 B. В сохранённых снимках CPU PSI some avg10
0.38–20.14%, memory some avg10 0.00%, OOM и swap counters Δ0.

Base — Public, anonymous Admin Login, pre-authority Setup при нуле активных
optional modules. Realistic — три активных exact модуля 1.0.0
(`example/minimal`, `northstar/noticeboard`, `example/notice-reader`),
фиксированные owner pins, тема System и настройки. Authenticated post-readiness
для 10-equivalent и O7 используют зафиксированные десять synthetic pins.
Для replacement сохраняются master и populated shared OPcache. Для fully cold
используется новый master с пустым OPcache для production scripts. Для
post-readiness измеряется отдельный запрос после зафиксированного smoke.
A и D сохраняют собственные asset generation и registry envelope.

| Снимок точной конфигурации | SHA-256 |
| --- | --- |
| `base-fixture-pins.json` | `37d4b8ad670e26de1f3df2b15a95bdf06cf878e1af141cf23dad43bcbaab279c` |
| `realistic-fixture-pins.json` | `893f7d628093e24f8811091d24c7afe5f2bffacfa26e4b6c701f49e9fcdf0929` |
| `realistic-after-fixture-pins.json` | `893f7d628093e24f8811091d24c7afe5f2bffacfa26e4b6c701f49e9fcdf0929` |
| `o7-pins-A.tsv` | `833659308b2c207c08de239b7ea5b71a184ab4ae10971bdcaa39afd6f21b5d51` |
| `o7-pins-D.tsv` | `833659308b2c207c08de239b7ea5b71a184ab4ae10971bdcaa39afd6f21b5d51` |
| `asset-comparison-boundary.json` | `306ba23633629a04c9d1080ca4a65ff8a45068bf2d57be234fa505d06bff3e9e` |
| `theme-settings-after.json` | `e68e083ed884470627434d2a88615ba7dcd7ff82d532c02168c51c171685c78d` |
| `environment-before.json` | `23bd3e909002ca3626eac2cefb5eb4fccdeb8aca43e9f2ea2c8c22338511194c` |

Исключение охватывает только exact A8 runtime, указанные pins, эти 11
workloads и этот local reference profile. Другие версии CMS, Stage 10,
Stage 11, commercial deployment, host environments и capacity profiles
требуют собственной применимой квалификации. Исключения Stage 7/8
сохраняют свою исходную область.

## Одиннадцать принятых исключением абсолютных FAIL

HTTP p95 и planning в мс. Контрольные значения и разности взяты из сырых
p95 с точностью до шести знаков. Проценты вычислены до округления, от
бюджета и контрольного Stage 8 соответственно. Все 11 строк превышают тот
же предел у Stage 8. Исторический A8 от 2 декабря показывает p95 в отдельном
профиле 4 vCPU, 4 GiB configured RAM и 24 других работающих контейнера.
Он сохраняет все 18 исходных FAIL вместе с более ранними результатами.

| № | Метрика и workload | Бюджет | Ист. A8 | Контроль Stage 8 | Контроль A8 | A8−бюджет | A8−Stage 8 | Абсолютный статус |
| --- | --- | ---: | ---: | ---: | ---: | ---: | ---: | --- |
| 1 | Base cold Public `/` | 43.000 | 55.803 | 48.123167 | 47.346041 | +4.346041 (+10.11%) | −0.777126 (−1.61%) | **FAIL** |
| 2 | Base cold Admin Login `/admin/login` | 42.000 | 49.635 | 45.488958 | 44.865583 | +2.865583 (+6.82%) | −0.623375 (−1.37%) | **FAIL** |
| 3 | Base cold pre-authority Setup `/setup` | 36.000 | 45.690 | 37.454583 | 36.781166 | +0.781166 (+2.17%) | −0.673417 (−1.80%) | **FAIL** |
| 4 | Realistic replacement Public `/` | 8.000 | 10.002 | 10.044833 | 10.162166 | +2.162166 (+27.03%) | +0.117333 (+1.17%) | **FAIL** |
| 5 | Realistic replacement authenticated `/admin` | 7.500 | 12.394 | 10.013833 | 10.091291 | +2.591291 (+34.55%) | +0.077458 (+0.77%) | **FAIL** |
| 6 | Realistic cold Public `/` | 43.000 | 60.486 | 57.062584 | 57.805917 | +14.805917 (+34.43%) | +0.743333 (+1.30%) | **FAIL** |
| 7 | Realistic cold authenticated `/admin` | 42.000 | 59.404 | 53.618167 | 55.814791 | +13.814791 (+32.89%) | +2.196624 (+4.10%) | **FAIL** |
| 8 | Realistic post-readiness Public `/` | 7.000 | 9.704 | 12.442459 | 8.264958 | +1.264958 (+18.07%) | −4.177501 (−33.57%) | **FAIL** |
| 9 | Realistic post-readiness authenticated `/admin` | 5.000 | 10.077 | 10.338250 | 12.059208 | +7.059208 (+141.18%) | +1.720958 (+16.65%) | **FAIL** |
| 10 | 10-equivalent post-readiness authenticated `/admin` | 5.000 | 6.096 | 7.651292 | 6.836708 | +1.836708 (+36.73%) | −0.814584 (−10.65%) | **FAIL** |
| 11 | O7 within-version ten-module planning | 0.500 | 0.551 | 0.707375 | 0.598875 | +0.098875 (+19.78%) | −0.108500 (−15.34%) | **FAIL** |

O7 within-version planning — `p95(10 enabled)−p95(0 enabled)`. У Stage 8
`2.124000−1.416625=0.707375` мс, у A8 `2.081875−1.483000=0.598875` мс
при лимите 0.500 мс. Прямой paired ten-module planning
`2.081875−2.124000=−0.042125` мс. Peak memory остаётся в пределах 2 MiB.
Within-version прирост равен 23 584 B на обеих версиях, paired ten — +5 776 B.
Exact artifact verification сохранена.

## Семь строк с PASS в контрольном профиле

Результаты приведены в мс. Для structured warm применяется исходный
сравнительный guard `max(2 мс, 10%)`, поэтому cap определяется своей
сопоставимой парой. Исторический FAIL каждого результата сохранён.

| Строка | Ист. A8 / ист. порог | Контроль Stage 8 | Контроль A8 | Порог контроля | История | Контроль |
| --- | ---: | ---: | ---: | ---: | --- | --- |
| Structured Empty warm, серия 3 | 5.980 / 4.833 | 3.020 | 3.118 | 5.020 | FAIL | PASS |
| Structured Empty cold | 57.231 / 55.000 | 49.305 | 49.512 | 55.000 | FAIL | PASS |
| Structured Simple warm, серия 1 | 6.085 / 5.757 | 5.375 | 3.309 | 7.375 | FAIL | PASS |
| Structured Stress warm, серия 3 | 12.237 / 11.871 | 8.351 | 8.145 | 10.351 | FAIL | PASS |
| Cold resolver Public | 2.182 / 1.750 | 1.700 | 1.727 | 1.750 | FAIL | PASS |
| Cold resolver Admin | 1.931 / 1.750 | 1.805 | 1.743 | 1.750 | FAIL | PASS |
| Cold resolver Setup | 4.136 / 1.750 | 1.648 | 1.707 | 1.750 | FAIL | PASS |

## Остаточные риски и основание принятия

Владелец принял ограниченный риск с учётом 25 других принятых локальных
критериев, общего для двух версий абсолютного превышения во всех 11 строках
и направления A8 (шесть улучшений, пять замедлений). Сопоставимые серии
обычного warm runtime не показывают систематического замедления.
На всех пяти realistic surfaces A8 имеет меньший p95 в сериях 1 и 3 и
больший в серии 2. Structured warm absolute/relative, base и structured
readiness, cold resolver во всех трёх scopes прошли. D4, D5, S1–S6,
writer fence и exact artifact verification действуют в принятой области.
Конкретный дополнительный дефект, для которого требуется менять production
code, этими данными не установлен.

| Realistic workload | Δ p95 | Остаточный риск |
| --- | ---: | --- |
| Replacement Public | +0.117 мс | 26 из 40 пар медленнее. Медиана парных дельт +0.112 мс. |
| Replacement authenticated Admin | +0.077 мс | 20 из 40 пар медленнее. При более низкой медиане A8 его p95 выше. |
| Cold Public | +0.743 мс | Знак разницы p95 меняется при исключении отдельных пар. |
| Cold authenticated Admin | **+2.197 мс (+4.10%)** | Положительная разница p95 сохраняется при исключении любой пары, диапазон +1.817…+2.321 мс. |
| Post-readiness authenticated Admin | **+1.721 мс (+16.65%)** | **12.059 мс при бюджете 5.000 мс, +141.18%**. Медиана парных дельт +0.073 мс. Знак разницы p95 чувствителен к паре. Причина хвоста **UNRESOLVED**. |

Во всех пяти строках по 40 из 40 запросов каждой версии выше своего
бюджета. Анализ исключения одной пары описывает чувствительность p95.
Причины всех 11 превышений остаются открытыми. Смена ресурсов и фоновой
нагрузки происходила одновременно, а release-specific asset metadata
сохранялась. Протокол фиксирует паузы в первых cold парах. Результат
относится к одному контролируемому A/D опыту. Ранее не сопоставленные
Stage 7 realistic workloads, Stage 5 warm guard со matching optional
deployments, исторический Stage 8 repeat без Setup и scope 256 файлов /
2 MiB сохраняют отдельные границы доказательства. Эти ограничения
зафиксированы в локальной приёмке, последовательность Roadmap сохраняется.

## Исходные доказательства

Сохранённые документы кампании — `Campaign-Protocol.ru.md`,
`Campaign-Execution-Notes.ru.md`, `Stage-9-Final-Controlled-Performance.ru.md`,
`Stage-9-Controlled-Decision-Matrix.ru.md`, `Stage-9-Controlled-Raw-Samples.ru.md`,
`Stage-9-Controlled-Preservation.ru.md`. Индекс raw evidence содержит 12
файлов и 20 304 строки. Расчёты и исходные 18 FAIL зафиксированы в
`Stage-9-Final-Decision-Matrix.ru.md` и `Stage-9-Remaining-FAIL.ru.md`.
Архивы и исходные доказательства остаются самостоятельными источниками.

[Матрица L01–L26](extension-lifecycle-regression-matrix.md) ·
[Запись приёмки](extension-lifecycle-acceptance.md).

## Последующая нормативная приёмка

По отдельному финальному решению владельца от 3 декабря 2026 г. ANN-007
принят, Stage 9 закрыт в квалифицированной локальной области. Текст
выше — запись исходного решения L23. Его числа, все 11 FAIL, исходный
A8 SHA-256 и границы исключения сохраняются. Для documentation-only
упаковки применимость зависит от доказанной идентичности runtime и
измеренных pins. [Финальная запись приёмки](extension-lifecycle-acceptance.md).
