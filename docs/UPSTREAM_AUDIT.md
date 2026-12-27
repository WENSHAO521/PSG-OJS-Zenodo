# 官方原始碼審計（UPSTREAM_AUDIT）

審計日期：2026-12-27。審計對象：`https://github.com/pkp/zenodo`，提交 `0d6d892`（2026-12-15）。
本倉庫的 `upstream-pkp` 分支就是這個提交的原樣副本。

標記說明：**已執行**＝實際跑過並看到結果；**讀碼**＝逐行讀過原始碼；**文件**＝只在官方文件中看到，未經程式驗證。

## 1. 結論

1. 官方外掛只支援 **OJS 3.6 以上**，而 OJS 3.6 截至審計日仍未發行。它在 OJS 3.5 上**不能安裝**（已執行，見 §3）。
2. 官方外掛是一個「文章匯出外掛」。它把已發表文章送到 Zenodo，**不會把 Zenodo DOI 寫回 OJS**，也沒有排版前預留 DOI、欄目級路由、歷史文章匹配、更正撤稿流程。
3. 可直接沿用的是它對 InvenioRDM API 行為的實測知識，以及元資料映射規則。骨架（基底類別、設定頁、匯出頁）綁定 3.6，不能沿用。
4. 授權為 GPL-3.0，與 OJS 相同，沒有授權衝突。

## 2. 倉庫維護狀態

| 項目 | 結果 |
|---|---|
| 預設分支 | `main`，遠端沒有其他分支 |
| 正式 Release | 無 |
| Tags | `ore-alpha1`、`ore-alpha2`、`ore-m23`、`ore-dr`、`ore-2026-08-31`、`ore-2026-10-13`、`ore-2026-10-21`。全部屬於 Open Research Europe 專案的里程碑，不是 OJS 對應版本 |
| `version.xml` | `1.0.0.0`，日期 2025-10-14，之後一年多的改動都沒有升版號 |
| 提交 | 87 次，2025-08-13 至 2026-12-15；主要維護者 Kaitlin Newson（82 次） |
| Issues | 2 個，均已關閉。#11 問能否用於 3.4／3.5，當日關閉 |
| Pull Requests | 13 個，均已關閉 |
| pkp-lib 相關未關閉議題 | #11925（使用者文件）、#13915（匯出外掛如何送出 HTML）、#13591（無法連線時狀態停在 Submitted）、#12152（貢獻者角色）、#13772（3.6 外掛相容性總表） |

## 3. 實際支援的 OJS 版本（已執行）

| 環境 | 結果 |
|---|---|
| OJS `main`（內部版號 3.6.0.0，未發行）＋ PHP 8.3 ＋ MariaDB 10.11 | 安裝成功；官方自帶 PHPUnit **158 項全部通過** |
| OJS **3.5.0-7** ＋ PHP 8.3 ＋ MariaDB 10.11 | 安裝時致命錯誤：找不到 `APP\plugins\PubObjectsExportGenericPlugin`；同一套測試 158 項中 **114 項錯誤** |

官方外掛依賴、但 3.5 沒有的東西（讀碼＋比對兩版原始碼）：

- `APP\plugins\PubObjectsExportGenericPlugin`
- `PubObjectsExportPlugin` 的 `EXPORT_STATUS_SUBMITTED/STALE/ERROR`、`updateStatus()`、`getPublicationFilter()`、`getAllDepositable*()`、`getExportableVersionStages()`
- `APP\publication\enums\VersionStage`、`versionStage/versionMajor/versionMinor` 欄位
- `PKP\author\contributorRole\*`（貢獻者角色與類型）
- `PKP\dataCitation\DataCitation`、核心 `funders` 資料
- `Publication::getPublisher()/getOnlineIssn()/getPrintIssn()/getPrimaryContextName()`
- `Repo::publication()->getVersionRelation()/getReviewDoiItemsGroupedByPublication()`
- `Plugin::getEncryptedSettingFields()`（3.6 核心才有的設定加密）

## 4. 依賴

- PHP：外掛自身沒有 `composer.json`，沿用 OJS 的要求（3.5 為 `^8.2`）。
- 第三方套件：全部來自 OJS 核心（Guzzle 7、Laravel、Carbon，均為 MIT）。外掛本身不引入新依賴。
- 資料庫：**沒有自己的資料表**。狀態存在 `submission_settings`／`publication_settings`，設定存在 `plugin_settings`。
- 佇列：需要 OJS 佇列有人執行（`job_runner`、排程任務或常駐 worker）。

## 5. API 使用情況

- 只用新版 InvenioRDM Records API，不使用舊版 `deposit/depositions`。
- 端點：`records`、`records/{id}/draft`、`draft/files`、`draft/actions/publish`、`draft/review`、`draft/actions/submit-review`、`records/{id}/communities`、`requests/{id}`、`requests/{id}/actions/accept|cancel`、`communities/{slug}`、`awards/{id}`。
- **沒有使用**：`draft/pids/doi`（預留 DOI）、`records/{id}/versions`（新版本）、`draft/actions/files-import`、`user/records`（查詢自己的記錄）。

詳見 `API_CAPABILITY_MATRIX.md`。

## 6. 逐項核查

| 核查項 | 官方現況 | 依據 |
|---|---|---|
| DOI 生成 | 有 OJS DOI 就以 `provider: external` 送出；勾選「Zenodo 鑄造」則不送 `pids`，由 Zenodo 在發布時自動生成 | 讀碼 `ZenodoJsonFilter::process()` |
| DOI 預留 | 沒有 | 讀碼 |
| DOI 讀取與回寫 | 沒有。README 明寫 “The DOI minted in Zenodo is not saved in OJS” | 讀碼＋文件 |
| 自動存儲觸發 | 每日排程 `ZenodoInfoSender`，只挑已發表而未存儲的文章。發表當下不觸發 | 讀碼 |
| 佇列 | 每篇一個 `ZenodoDeposit` 工作，逾時 300 秒 | 讀碼 |
| 重試 | 沿用 `BaseJob`：最多 3 次、固定間隔 5 秒。408／429／5xx／無回應會重試，其他 4xx 不重試。**不讀 `Retry-After`** | 讀碼 |
| 建立草稿逾時 | 直接重試，再送一次 `POST /records`，**可能產生重複草稿** | 讀碼 `sendDraft()` |
| 元資料 | 標題、譯名、摘要、作者、ORCID、ROR、參考文獻、授權、語言、日期、期刊卷期頁、ISSN、資助。相當完整 | 讀碼＋測試 |
| Communities | 每刊一個社群；支援送審、已發表後加入、自動接受 | 讀碼 |
| Embargo | 只支援「訂閱制期刊且卷期設了開放日期」 | 讀碼 |
| 版本 | 每個主版本各建一筆**獨立**記錄，用 `isnewversionof` 關聯。**不使用** Zenodo 原生版本鏈，因此沒有共同的 Concept DOI | 讀碼 |
| 檔案 | 三步上傳（登記、內容、提交）。上傳全部有檔案的 galley，**不分是否補充檔**；無大小、數量、校驗和檢查 | 讀碼 `depositFiles()` |
| 權限 | 依賴匯入匯出外掛頁本身的權限（期刊經理以上） | 讀碼 |
| 安裝 | 以 `filterConfig.xml` 註冊篩選器 | 讀碼 |
| 升級、卸載 | 沒有遷移腳本，沒有卸載處理 | 讀碼 |

## 7. 重用分類

**可以直接重用（保留版權聲明）**
- 授權網址轉 CC 識別碼、ISO 639-3 語言、譯名與副標題、ROR 正規化、標題最短 3 字元等映射規則。
- 社群送審的錯誤判讀：「open review」、「already included」、「open inclusion request」。
- 一項實測知識：`GET …/draft/review` 會回 500，應改讀草稿的 `parent.review` 或 requests API。
- 已刪記錄回 410 的處理方式、暫時性錯誤的分類方式。

**需要相容性移植**
- `ZenodoJsonFilter`：改用 3.5 的作者、參考文獻、卷期與期刊介面。
- 獎助資料：3.5 核心沒有，只能在裝有 Funding 外掛時讀取。

**需要重構**
- `ZenodoExportPlugin`：約 1,500 行，HTTP、狀態、業務規則、匯出頁混在一起。
- 重試與冪等：改為先觀察遠端狀態再動作。

**需要新增**
- DOI 路由、預留、回寫、鎖定、解析驗證；Crossref 隔離；歷史文章中心；原生版本鏈；更正撤稿；檔案指紋；稽核記錄；POSI；管理介面。

**有風險或應棄用**
- API 金鑰以 `value` 屬性輸出到設定頁 HTML（`templates/settingsForm.tpl`），瀏覽器端可讀到。
- 上游錯誤內容原樣寫入通知與狀態欄。
- 逾時後直接重建草稿。

**尚未驗證**
- 官方外掛對真實 Zenodo／Sandbox 的行為。審計環境的網路不允許連線 `zenodo.org` 與 `sandbox.zenodo.org`，因此本次**沒有**做任何真實請求。

## 8. 授權

- 外掛：GPL-3.0（`LICENSE`）。版權：Simon Fraser University、John Willinsky。
- OJS／pkp-lib：GPL-3.0。
- 本專案同樣以 GPL-3.0 發行，保留原始版權聲明，在修改過的檔案上另加說明。無衝突。
