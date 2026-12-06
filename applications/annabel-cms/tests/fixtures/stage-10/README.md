# Векторы G1

`license-request-vector.json` содержит 653 байта утверждённого ANN-009 envelope без завершающего перевода строки. SHA‑256 `5b187c4cdec97f5168cfb2fe390c0f2a005840aede50366b2af57a234f8321ed`. RFC 8032 §7.1 TEST 1 seed используется только для воспроизводимой синтетической проверки. `verify-signature.mjs` независимо канонизирует JSON и проверяет Ed25519 средствами Node.js.

`copy-protocol.py` формирует только временный G1 consumer из PHP-исходников canonical subtree. Manifest сортируется по ASCII-именам внутренних файлов. В нём нет внешних путей, владельцев или timestamps. Временный consumer получает опубликованные зависимости отдельно и запускается без monorepo. Скрипт не является publisher, installer или build workflow.
