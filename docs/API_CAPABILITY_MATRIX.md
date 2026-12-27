# API 能力矩陣（API_CAPABILITY_MATRIX）

資料來源：

- [Zenodo 開發者文件](https://developers.zenodo.org/)（2026-12-26 快照）
- [InvenioRDM REST API 文件](https://inveniordm.docs.cern.ch/reference/rest_api_index/)
- 原始碼：`zenodo/zenodo-rdm`（2026-12-18，`5d34445`）、`inveniosoftware/invenio-rdm-records`（2026-12-18）、`invenio-drafts-resources`、`invenio-records-resources`

**以下來自文件與伺服器端原始碼。最後一欄寫明哪些已在真正的 Zenodo Sandbox 驗證（從 GitHub Actions 連線），「未」表示還沒有。**

## 新舊 API

| | 舊版 Deposit API | InvenioRDM Records API |
|---|---|---|
| 端點 | `/api/deposit/depositions` | `/api/records`、`/api/records/{id}/draft` |
| 預留 DOI | `metadata.prereserve_doi`，建立時自動產生 | 獨立動作 `POST …/draft/pids/doi` |
| 檔案 | 單檔 100 MB（舊檔案 API） | 每記錄 50 GB、100 個檔案 |
| 多語標題、資助結構、社群送審 | 有限 | 完整 |
| 官方外掛使用 | 否 | 是 |
| 本專案 | **不使用** | 使用 |

官方文件沒有給出舊版 API 的停用日期。權杖範圍（`deposit:write`、`deposit:actions`）由兩套 API 共用。

## 需求對照

| 需求 | 能否做到 | 端點或依據 | 說明 | 真實驗證 |
|---|---|---|---|---|
| 建立草稿 | 可以 | `POST /records` → 201 | 元資料有誤仍會回 201，錯誤放在回應的 `errors`，必須檢查 | 2026-12-27 Sandbox |
| 預留 DOI | 可以 | `POST /records/{id}/draft/pids/doi` → 201 | 已存在時回 400 “A PID already exists for type doi” | 2026-12-27 Sandbox（“already exists” 的 400 未遇到） |
| 發布前 DOI 是否已註冊 | **沒有** | 文件：發布時才註冊 | 介面必須分開顯示「已預留」與「已註冊」 | 未 |
| 更新草稿保留 DOI | 可以 | `PUT /records/{id}/draft` | 目前原始碼在請求沒有 `pids` 時會保留原值；本專案一律明確帶上，不依賴這一點 | 2026-12-27 Sandbox（明確帶上 `pids`） |
| 使用既有 DOI | 可以 | `pids.doi.provider = external` | 不能是 Zenodo 自己的前綴 | 2026-12-27 Sandbox（草稿階段） |
| 檔案上傳 | 可以 | `POST …/files` → `PUT …/content` → `POST …/commit` | 空檔案會被拒絕 | 2026-12-27 Sandbox（小檔） |
| 斷點續傳 | **不能** | 新 API 的一般傳輸沒有續傳 | 改為安全重試：先列出遠端檔案，只補傳缺少或不符的 | 未 |
| 遠端 SHA-256 | **不能** | 遠端只提供 `md5:` 校驗和 | 本地記 SHA-256；遠端比對用 MD5 與大小 | 2026-12-27 Sandbox（MD5 比對成功） |
| 發布 | 可以 | `POST …/draft/actions/publish` → 202 | 不可逆 | 2026-12-27 Sandbox |
| 查詢自己的草稿 | 可以 | `GET /user/records?q=` | 用於逾時後找回已建立的草稿。索引有延遲 | 2026-12-27 Sandbox |
| 冪等鍵 | **不能** | API 沒有這種標頭 | 改用「先查再做」＋唯一標記＋資料庫鎖 | — |
| 修改已發布元資料 | 可以 | `POST …/draft` → `PUT` → `publish` | 重複呼叫 `POST …/draft` 會取回同一草稿 | 2026-12-27 Sandbox |
| 修改已發布檔案 | 原則上不能 | Zenodo 設有發布後 30 天的寬限政策，需另走 `file-modification` | 本專案不自動使用，改用新版本或人工處理 | 未 |
| 新版本 | 可以，但**僅限 Zenodo DOI** | `POST /records/{id}/versions` | `RDM_ALLOW_EXTERNAL_DOI_VERSIONING = False`：使用外部 DOI（如 Crossref）的記錄不能建立新版本 | 2026-12-27 Sandbox（建立草稿與預留 DOI） |
| Concept DOI | 可以讀取 | 已發布記錄的 `parent.pids.doi` | 只在 Zenodo DOI 記錄存在 | 2026-12-27 Sandbox |
| 社群送審（草稿） | 可以 | `PUT …/draft/review` → `POST …/actions/submit-review` | 草稿階段**只能送一個社群**；送審未決時不能直接發布 | 未 |
| 社群加入（已發布） | 可以，可多個 | `POST /records/{id}/communities` | 回傳 `processed`、`errors` | 2026-12-27 Sandbox（一個社群） |
| 社群審核狀態 | 可以 | `GET /requests/{id}` | 草稿送審的 `GET …/draft/review` 據官方外掛記載會回 500 | 2026-12-27 Sandbox（退回、重新提交、接受） |
| 父子社群 | 不假定 | — | 需求已禁止假定 | — |
| Embargo | 可以 | `access.embargo` | 日期必須在未來 | 未 |
| 標記撤稿 | **沒有專用欄位** | 詞彙表沒有 “retracted” | 以關聯識別碼＋附加說明呈現，另開人工任務 | 2026-12-27 Sandbox（附加說明已寫入） |
| 更正關聯 | **沒有專用關係類型** | `relation_types.yaml` 沒有 “iscorrectedby” | 以 `isreferencedby`／`references` 關聯，語意寫在說明中 | 未 |
| 刪除已發布記錄 | API 有，本專案**禁用** | `DELETE /records/{id}/delete` | 程式中沒有這個呼叫 | — |
| 權杖權限查詢 | **沒有端點** | — | 只能以安全的唯讀請求測試連線；寫入權限要到第一次建立草稿才能確定 | 未 |

## 實測發現

- **回應格式**：`Accept: application/json` 時，Zenodo 的記錄端點回覆舊版格式，沒有 `pids` 與 `parent`，讀不到預留的 DOI。必須要求 `application/vnd.inveniordm.v1+json`。
- **無效權杖**：Zenodo 把不認得的權杖當成沒有權杖，回覆 403 “Permission denied.”，不是 401。

## 限制值

| 項目 | 值 | 來源 |
|---|---|---|
| 速率（登入） | 每分鐘 100 次、每小時 5,000 次 | 開發者文件 |
| 速率（訪客） | 每分鐘 60 次、每小時 2,000 次 | 開發者文件（原始碼設定值不同，以文件為準） |
| 搜尋 | 每分鐘 30 次 | 開發者文件 |
| 檔案 | 100 個、合計 50 GB | 開發者文件、`invenio.cfg` |
| 標題、說明 | 至少 3 個字元 | `services/schemas/metadata.py` |
| 正式 DOI 前綴 | `10.5281/zenodo.` | `invenio.cfg` |
| Sandbox DOI 前綴 | `10.5072`（測試前綴，不會解析） | 開發者文件 |

## 對需求的影響

1. **「斷點恢復」**做不到位元組級續傳，以檔案級安全重試代替。
2. **Crossref 文章的補充性存儲**可以做，但之後不能在 Zenodo 建新版本，只能更新元資料，或由管理員另行處理。
3. **多社群**須在發布後加入；發布前只能送一個。本外掛一律在發布後提交，社群的決定因此不影響 DOI。
4. **API Permission Check** 只能部分自動化。
5. **撤稿狀態**無法成為 Zenodo 上的正式狀態，只能用說明與關聯表達。
