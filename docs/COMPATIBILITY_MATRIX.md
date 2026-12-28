# 相容性矩陣（COMPATIBILITY_MATRIX）

原則：沒有實際安裝並跑過整合測試的版本，一律標為「未支援」。

## OJS 版本

| OJS | 狀態 | 本外掛 | 官方 pkp/zenodo |
|---|---|---|---|
| 3.5.0-7（2026-12-04） | 目前最新 3.5 | 支援，全部測試通過 | 不能安裝（已執行） |
| 3.5.0-3 至 3.5.0-6 | 舊修補版 | 支援，全部測試通過 | 不能安裝（官方說明） |
| 3.5.0-0 至 3.5.0-2 | 舊修補版 | 支援，全部測試通過；見下方說明 | 不能安裝（官方說明） |
| 更新的 3.5.x | 尚未發行 | 可啟用，但會顯示「未測試」，且不能切換到正式環境 | — |
| `main`（內部版號 3.6.0.0） | **未發行**。GitHub 里程碑目標日為 2026-12-31，2026-10-17 的快照完成 67% | 未支援。相容層會拒絕啟用業務功能 | 158 項測試通過（已執行） |
| 3.4 及更早 | — | 不支援 | 不能安裝 |

舊版本的兩個 OJS 自身問題（與本外掛無關）：

- 3.5.0-0 至 3.5.0-2：OJS 全新安裝的最後一步會下載機構名單（ROR）。名單格式已變，安裝會中斷。測試時讓這一步連不上網路，OJS 就會略過。已安裝好的網站不受影響。
- 3.5.0-0 等早期版本：期刊把 DOI 建立時機設為「從不」時，發表文章仍會建立期刊 DOI。走 Zenodo 渠道的文章由本外掛擋下，不受影響。

官方維護者在 issue #11 明確表示不會回移到舊版，因此 3.5 的支援必須由本專案自行維護。

## 3.5 與 3.6 的實際介面差異（逐檔比對兩版原始碼）

| 範圍 | 3.5.0-7 | 3.6（`main`，仍可能變動） | 對策 |
|---|---|---|---|
| 匯出外掛基底 | `PubObjectsExportPlugin`，狀態只有三種 | 新增 `PubObjectsExportGenericPlugin` 與多種狀態 | 不繼承，使用自己的狀態機與資料表 |
| 版本欄位 | `publication.version`（整數） | `versionStage`、`versionMajor`、`versionMinor` | `CompatibilityLayer::publicationVersionLabel()` |
| 貢獻者 | 以 `userGroupId` 區分角色，全部是個人 | `contributorRole`、`contributorType` | `CompatibilityLayer::contributors()` |
| 參考文獻 | `Citation` 只有原文，沒有結構化識別碼 | 有 `doi`、`arxiv` 等欄位 | 3.5 只從原文擷取**明確寫出**的 DOI |
| 資助資料 | 核心沒有（可裝 Funding 外掛） | 核心 `funders` | 選用讀取，沒有就不送 |
| 資料引用 | 沒有 | `dataCitations` | 3.5 不送 |
| 設定加密 | 外掛須自行處理，核心提供 `app()->encrypt()` | `getEncryptedSettingFields()` | 自建金鑰保管，兩版通用 |
| 發布流程 | `Publication::publish::before`、`Publication::publish` | 保留，另加 `Publication::updateVersion::before` | 只用共有的鉤子 |
| 提交狀態鉤子 | `Hook::call('Submission::updateStatus')` | 改為 `Hook::run(...)` | 不依賴此鉤子 |
| 文章序號 | 沒有 `articleNumber` 欄位 | 有 | 3.5 以 `pages` 為準 |

## 3.5 用到的擴展點

| 用途 | 機制 | 性質 |
|---|---|---|
| 錄用、進入製作 | `Decision::add` | 官方鉤子 |
| 發表前檢查 | `Publication::validatePublish` | 官方鉤子 |
| 發表、撤回、編輯、新版本、刪除 | `Publication::publish`、`::unpublish`、`::edit`、`::version`、`::delete::before` | 官方鉤子 |
| 後台頁 | `LoadHandler`、`TemplateManager::display`、`TemplateManager::setupBackendPage` | 官方鉤子 |
| REST API | 3.5.0-4 起：`APIHandler::endpoints::plugin`；3.5.0-0 至 3.5.0-3 沒有這個鉤子，改在 `Dispatcher::dispatch` 回應本外掛自己的網址（`classes/compat/PluginApi.php`） | 官方鉤子 |
| 背景工作 | `PKP\jobs\BaseJob` | 官方佇列 |
| 排程 | `PKP\plugins\interfaces\HasTaskScheduler` | 官方介面 |
| 資料表 | `Plugin::getInstallMigration()` | 官方機制 |
| 阻止為 Zenodo 欄目鑄造 Crossref DOI | 以 `app()->extend()` 擴展 `APP\doi\Repository` | Laravel 容器的公開方法，**不是** PKP 文件明列的外掛介面 |
| 阻止 Zenodo DOI 進入 Crossref 工作 | Laravel 佇列事件 `JobProcessing` | Laravel 公開事件 |

最後兩項的原因：OJS 3.5 的 `mintPublicationDoi()`、`depositAll()` 與 `DepositSubmission` 都沒有可攔截的鉤子。
替代做法只有修改核心，這是需求明文禁止的。為控制風險：

- 覆寫的方法簽名由契約測試逐一核對。
- 擴展沒有生效時，診斷頁會報錯，且不能切換到正式環境。
- 所有覆寫在路由為 Crossref 時一律呼叫原方法。

## 執行環境

| 項目 | 要求 | 已測 |
|---|---|---|
| PHP | 8.2 以上（OJS 3.5 的要求） | 8.2、8.3（整合測試）；8.4（僅語法檢查） |
| MariaDB／MySQL | 依 OJS 要求 | MariaDB 10.11、MySQL 8.0 與 8.4 |
| PostgreSQL | 依 OJS 要求 | PostgreSQL 16 |
| 佇列 | `job_runner`、排程處理或常駐 worker 任一 | `job_runner` 與 `jobs.php work` |
