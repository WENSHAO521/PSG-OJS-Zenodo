# 測試報告

2026-12-28，版本 0.9.4.0，OJS 3.5.0-0 至 3.5.0-7。GitHub Actions 的即時結果見倉庫的 Actions 頁。

## 結論

- 在 OJS 3.5.0-0 至 3.5.0-7 **八個版本**上，安裝、使用、升級、停用、卸載全部通過。每個版本都跑同一套測試。
- 核心流程已在**真正的 Zenodo Sandbox** 通過：連線測試、預留 DOI、回寫 OJS、取消預留、上傳 PDF、發布、核對、修改標題、標記撤稿、以 DOI 找回記錄。新版本預留 DOI、補充副本保留原 DOI 也已通過，兩者都只測到草稿，沒有發布。社群的提交、退回、重新提交和接受也已通過。
- 其餘 Zenodo 行為只用**模擬伺服器**測過。
- **從未連線到 Zenodo 正式環境**，因此不宣稱達到正式可用。

## 跑過並通過的

| 測試 | 數量 | 環境 |
|---|---|---|
| 單元：規則、狀態、四種語言文字完整性 | 14 項 | PHP 8.2、8.3 |
| 整合：真實 OJS、真實資料庫、模擬 Zenodo | 109 項 | PHP 8.2、8.3；MariaDB 10.11 與 PostgreSQL 16 |
| 真正的 Zenodo Sandbox | 8 項 | GitHub Actions，PHP 8.3、MariaDB |
| HTTP：真實 OJS 網站與真實佇列，以不同身分登入 | 11 項 | MariaDB |
| 介面：用 OJS 自己的前端程式操作後台 11 頁（四種語言）與編輯面板 | 7 項 | jsdom |
| 介面：在 Chrome 中逐頁打開、預留 DOI、截圖，檢查沒有程式錯誤、頁面沒有超出寬度 | 2 項 | GitHub Actions |
| 安裝檔：安裝、使用、帶資料升級、停用、匯出、卸載 | 1 套 | MariaDB |
| 靜態分析 PHPStan 第 5 級、PKP 程式碼規範、npm audit | 無錯誤 | |

以上項目由 GitHub Actions 執行，每次提交的結果見 Actions 頁。Sandbox 測試為 2026-12-27 的執行 `52125717506`（六項）和 `52129462193`（社群），以及 2026-12-28 的 `52225337884`（大型檔案：95 MB 的 PDF 和 1 GB 的壓縮檔，67 秒，記憶體最多 68 MB；草稿已刪除）和 `52227363776`（發布有其他 DOI 的文章副本，記錄 `670552`），留下的測試記錄包括 Sandbox 的 `670443`、`670450` 和 `670452`。介面截圖在倉庫的 `pictures` 分支。

## OJS 3.5 各版本

| OJS | 單元與整合（MariaDB） | 單元與整合（PostgreSQL） | 安裝檔、HTTP、介面、Chrome |
|---|---|---|---|
| 3.5.0-0 | 通過 | 通過 | 通過 |
| 3.5.0-1 | 通過 | 通過 | 通過 |
| 3.5.0-2 | 通過 | 通過 | 通過 |
| 3.5.0-3 | 通過 | 通過 | 通過 |
| 3.5.0-4 | 通過 | 通過 | 通過 |
| 3.5.0-5 | 通過 | 通過 | 通過 |
| 3.5.0-6 | 通過 | 通過 | 通過 |
| 3.5.0-7 | 通過 | 通過 | 通過 |

真正的 Zenodo Sandbox 測試在 3.5.0-7 執行，其他版本使用模擬的 Zenodo。

## 需求列出的 20 項重點

| # | 項目 | 結果 | 測試 |
|---|---|---|---|
| 1 | Crossref 欄目正常發表 | 通過（以記錄用的註冊機構替代，未送往 Crossref） | `GuardTest` |
| 2 | Zenodo 欄目自動預留 | 通過 | `LifecycleTest` |
| 3 | DOI 正確回寫 | 通過 | `WorkflowTest` |
| 4 | 已有 DOI 不重複註冊 | 通過 | `GuardTest`、`HistoryTest` |
| 5 | Zenodo DOI 不進入 Crossref 工作 | 通過 | `GuardTest` |
| 6 | 免費欄目與其他欄目並存 | 通過 | `GuardTest` |
| 7 | 同一期刊多個渠道 | 通過 | `GuardTest` |
| 8 | 多期刊隔離 | 通過 | `HttpTest`、`SecurityTest` |
| 9 | 重複點擊不重複建立 | 通過 | `RecoveryTest`、`HttpTest` |
| 10 | 逾時後正確恢復 | 通過 | `RecoveryTest` |
| 11 | 權杖失效提示 | 通過 | `RecoveryTest`、`SecurityTest` |
| 12 | 檔案校驗失敗阻止發布 | 通過 | `FilesTest` |
| 13 | 歷史文章匹配既有記錄 | 通過 | `HistoryTest` |
| 14 | 更正公告關聯原文 | 通過 | `LifecycleTest` |
| 15 | 撤稿狀態 | 通過 | `LifecycleTest`、`HttpTest` |
| 16 | 升級後資料完整 | 通過（目前只有一個資料表版本，跨版本遷移要到下一版才能真正驗證） | `package.sh`、`MaintenanceTest` |
| 17 | 停用後 OJS 正常 | 通過 | `package.sh` |
| 18 | Sandbox 與正式環境隔離 | 通過 | `SecurityTest`、`GuardTest` |
| 19 | 未授權者不能看其他期刊 | 通過 | `HttpTest` |
| 20 | POSI 異常不影響發表 | 由設計保證：介面唯讀，發表流程不呼叫 POSI | — |

## 還沒有驗證的

- Sandbox 上的多個社群與限流，以及新版本的「發布」一步：只用模擬伺服器測過。
- 後台介面直接操作真正的 Sandbox：Sandbox 測試是由程式呼叫同一套流程，沒有經過網頁。
- 真正的 Crossref 測試系統：隔離已驗證，但沒有實際送過 Crossref。
- OJS 3.6、MySQL 8。
- 自訂佈景主題。更正與撤稿公告使用標準掛鉤 `Templates::Article::Main`，佈景主題拿掉它就不會顯示。
- 版面是否合用，要由實際使用的編輯判斷；螢幕閱讀器沒有測過。
- 手機：OJS 後台的選單在手機上一直展開，外掛頁面需要左右捲動。
- OJS 3.5.0-7 自己的翻譯不完整（簡體中文約 64%，繁體中文約 30%，韓文約 6%），缺少的選單文字會顯示成 `##...##`。外掛自己的文字四種語言都完整。
- 數 GB 以上的檔案與大量文章（數千篇）的實際速度。
- Funding 外掛的資助資料：依其原始碼撰寫，沒有整合測試。

## 測試中發現並修正的問題

0.9.4，由大型檔案測試發現：

- 檢查 PDF 裡的 DOI 時會把整份檔案載入記憶體。伺服器只給 PHP 256 MB 時，近 100 MB 的 PDF 會讓工作中斷。現在分段讀取，2 GB 以下的 PDF 都會檢查。

0.9.3，由舊版 OJS 發現：

- 3.5.0-0 至 3.5.0-3 不支援外掛自己的介面，後台頁面無法載入資料。

0.9.1，由真正的 Sandbox 發現：

- **0.9.0 讀不到預留的 DOI**：Zenodo 對一般 JSON 請求回覆舊版格式。模擬伺服器原本沒有這個差異，現已補上。
- 無效權杖被說成「權限不足」：Zenodo 對不認得的權杖回覆 403。

0.9.0：

- 確認視窗按「確定」一律被當成取消，後台的發布、取消預留和批次都無法執行。
- 已發表文章的政策固定時，誤用 OJS 預設渠道。
- 文章舊資料再次儲存時，會清掉剛寫入的 DOI。
- 取消預留後留下沒有主人的 DOI。
- 歷史文章的補充副本，會因 PDF 沒有標示 DOI 而無法發布。
- 尚未在 OJS 發表的文章也顯示「在 Zenodo 發布」。

## 自己執行

```
tests/ci/setup-ojs.sh /tmp/ojs 3_5_0-7 mysqli
cd /tmp/ojs
php lib/pkp/lib/vendor/bin/phpunit --configuration lib/pkp/tests/phpunit.xml --no-coverage plugins/generic/psgZenodo/tests/integration
```
