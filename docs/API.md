# API

## POSI 資料介面

`GET /<期刊>/api/v1/psgZenodoPosi`

| 參數 | 說明 |
|---|---|
| `count` | 每頁筆數，最多 100 |
| `offset` | 起始位置 |
| `changedSince` | ISO 8601 日期；文章、記錄或公告在此之後有變更的 |

標頭 `X-Posi-Key`：期刊設定金鑰時必填。關閉或金鑰錯誤一律回 404。

回應：`{"total": 12, "offset": 0, "count": 100, "items": [...]}`，每筆含 `submission_id`、`title`、`issn`、`date_published` 以及：

| 欄位 | 內容 |
|---|---|
| `doi`、`doi_provider`、`doi_registration_agency` | `crossref`、`zenodo`、`other` 或 `null`；測試 DOI 一律不輸出 |
| `doi_verification_status` | `verified`（實際查到可解析）、`unresolved`、`registered`（OJS 記載已註冊）、`unverified` |
| `doi_verified_at`、`repository_verified_at` | ISO 8601 |
| `repository_provider`、`repository_record_id`、`repository_record_url` | 只有正式環境且已發布的記錄 |
| `repository_status`、`repository_version` | |
| `repository_concept_doi`、`repository_version_doi` | |
| `repository_file_checksum` | `[{"file", "sha256", "repository"}]` |
| `correction_status`、`retraction_status` | 公告類型或 `null` |

## 後台 API

`/<期刊>/api/v1/psgZenodo/...` 供本外掛的介面使用，需要登入。變更類請求要帶 `X-Csrf-Token`。路由與權限定義在 `api/v1/PsgZenodoController.php`，不保證跨版本相容。
任何回應都不含權杖。


### DOI 路由生效日期

`GET policies` 的集團、期刊及欄目資料增加 `effectiveFrom`（YYYY-MM-DD；空字串表示不限日期）、`priorRoute`（舊路由，預設 `crossref`）。`PUT policies` 或 `PUT policies/{scope}/{scopeId}` 接受相同欄位，未提供時保留已儲存的轉換設定；明確傳入空字串或 JSON `null` 移除日期（OJS 的 HTTP 中介軟體會將空字串轉為 `null`）；兩者與省略欄位的行為不同。無效日期、未知路由或文章層級的日期轉換會拒絕儲存（400）。批次仍為原子操作。日期路由分頁明確傳入 `dateOnly: true`（JSON 布林值）、`effectiveFrom` 及 `priorRoute`，不傳入 `route`、`mode` 或 `communities`，以保留資料庫現有渠道、模式及社群；普通 DOI 路由分頁省略日期欄位，因此保留既有日期規則。文章詳情增加 `initialSubmissionDate`（YYYY-MM-DD 或 null），實際路由已含首次投稿日期判定。日期按 OJS 儲存的日曆日判定，不使用錄用、出版或付款日期。
