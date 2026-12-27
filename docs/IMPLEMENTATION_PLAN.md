# 實施方案（IMPLEMENTATION_PLAN）

依審計結果於 2026-12-27 更新。進度見 `PROGRESS.md`。

## 1. 審計後的調整

| 原需求 | 調整 | 原因 |
|---|---|---|
| 在官方外掛上直接擴展 | 新外掛 `psgZenodo`，移植官方的映射與 API 知識 | 官方骨架在 3.5 不存在；獨立名稱也避免日後與官方外掛衝突 |
| `compat/ojs-3.5`、`compat/ojs-3.6` 分支 | 單一程式碼＋相容層 | 避免長期分叉。分支只保留 `main`、`develop`、`upstream-pkp` |
| 斷點續傳 | 檔案級安全重試 | 新 API 沒有續傳 |
| 遠端 SHA-256 校驗 | 本地 SHA-256，遠端以 MD5＋大小比對 | API 只給 MD5 |
| 發布前送審社群 | 全部在發布後才提交 | 草稿只能送一個社群，且會讓社群的決定卡住 DOI 註冊 |
| 撤稿狀態同步 | 關聯＋說明＋人工任務 | Zenodo 沒有撤稿狀態 |
| POSI 同步 | 提供唯讀資料介面，不主動推送 | POSI 目前沒有接收端點，也不讀 OJS（見 §5） |
| OJS 3.6 | 相容層預留，不宣稱支援 | 尚未發行 |

## 2. 架構

外掛代號 `psgZenodo`，命名空間 `APP\plugins\generic\psgZenodo`，**全站外掛**（由網站管理員啟用一次，各期刊各自開關）。
設為全站的原因：OJS 的背景工作可能在別的期刊的請求中執行，只有全站載入才能保證 Zenodo DOI 永遠不會被送往 Crossref。

| 模組 | 目錄 |
|---|---|
| 相容層 | `classes/compat` |
| API 客戶端 | `classes/api` |
| DOI 識別、路由、預留、回寫、驗證 | `classes/doi` |
| 元資料映射 | `classes/metadata` |
| 檔案 | `classes/files` |
| 同步、狀態機、對帳 | `classes/sync` |
| 社群 | `classes/community` |
| 版本、更正、撤稿 | `classes/lifecycle` |
| 歷史文章 | `classes/history` |
| 工作佇列 | `classes/queue`、`jobs` |
| 稽核 | `classes/audit` |
| 權杖、權限、遮蔽 | `classes/security` |
| POSI | `classes/posi` |
| 資料表 | `classes/migration` |
| REST API | `api/v1` |
| 介面 | `pages`、`templates`、`js`、`css`、`locale` |

## 3. 核心規則

1. **先觀察，再動作**：每一步先讀遠端狀態。逾時不等於失敗。
2. **一個版本、一個環境、一列記錄**：由資料庫唯一約束保證。
3. **狀態分開**：DOI、檔案、記錄、社群、OJS 發表、生命週期各自一欄。
4. **鎖**：以資料庫租約鎖，多台伺服器也適用。
5. **預設全部關閉**，環境預設 Sandbox。

## 4. 階段

| 階段 | 內容 | 驗收方式 |
|---|---|---|
| 1 | 審計與六份文件 | 本文件 |
| 2 | 相容層、資料表、路由、API 客戶端、模擬伺服器 | 單元＋整合 |
| 3 | 預留、回寫、Crossref 隔離、狀態機、佇列 | 整合，含逾時與失敗注入 |
| 4 | 元資料、檔案、社群、發布、更新 | 整合 |
| 5 | 歷史文章、版本、更正撤稿 | 整合 |
| 6 | 權限、REST API、後台介面、四種語言 | 權限測試＋瀏覽器測試 |
| 7 | POSI、CI、打包、文件 | 全新安裝與升級測試 |
| 8 | Sandbox 實測 | **需要你提供 Sandbox 權杖（存為密鑰，不經對話）** |

## 5. POSI 的實際情況（讀過 `posi-engine`、`posi-data`、網站倉庫）

- POSI 目前**不直接讀 OJS**，而是用期刊 ISSN 向 Crossref 查文章；Crossref 完全沒有時才改查 DataCite。
- 需求列出的 16 個欄位，目前在 POSI 的資料結構中都不存在。
- **重要**：同一期刊若部分文章用 Crossref、部分用 Zenodo，POSI 只會看到 Crossref 的部分（`scripts/run-pcs-etl.mjs`、`scripts/run-works-etl.mjs`）。這不是扣分，但 Zenodo 文章會完全不計入。要修正必須改 POSI 倉庫，不在本專案範圍。
- 為了讓 DataCite 查詢能找到文章，元資料必須帶期刊 ISSN；本專案會確保這一點。

## 6. 需要你決定或授權的事項

- Sandbox 帳號與權杖。
- 任何正式環境部署與真實 DOI 註冊。
- 是否把 A1（金鑰回填）回報給 PKP。
- 是否修改 POSI 的混合 DOI 計數。
