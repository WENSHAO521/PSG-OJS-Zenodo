# 測試報告

2026-12-27，版本 0.9.0.0，OJS 3.5.0-7。GitHub Actions 的即時結果見倉庫的 Actions 頁。

## 結論

- 在真實 OJS 3.5.0-7 上，安裝、使用、升級、停用、卸載全部通過。
- Zenodo 端使用**模擬伺服器**，依 InvenioRDM 原始碼的行為撰寫。
- **從未連線到真正的 Zenodo Sandbox 或正式環境**，因此不宣稱達到正式可用。

## 跑過並通過的

| 測試 | 數量 | 環境 |
|---|---|---|
| 單元：規則、狀態、四種語言文字完整性 | 14 項 | PHP 8.2、8.3 |
| 整合：真實 OJS、真實資料庫、模擬 Zenodo | 109 項 | PHP 8.2、8.3；MariaDB 10.11 與 PostgreSQL 16 |
| HTTP：真實 OJS 網站與真實佇列，以不同身分登入 | 11 項 | MariaDB |
| 介面：用 OJS 自己的前端程式操作後台 11 頁與編輯面板 | 5 項 | jsdom |
| 介面：在 Chrome 中逐頁打開、預留 DOI、截圖，檢查沒有程式錯誤、頁面沒有超出寬度 | 1 項 | GitHub Actions |
| 安裝檔：安裝、使用、帶資料升級、停用、匯出、卸載 | 1 套 | MariaDB |
| 靜態分析 PHPStan 第 5 級、PKP 程式碼規範、npm audit | 無錯誤 | |

以上項目 2026-12-27 在 GitHub Actions 全部通過（提交 `32699d1`）。Chrome 截圖存在該次執行的 `pictures` 檔案，**還沒有人看過版面是否美觀好讀**。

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

- 真正的 Zenodo Sandbox：`.github/workflows/sandbox.yml` 已寫好，需要密鑰才能跑。
- 真正的 Crossref 測試系統：隔離已驗證，但沒有實際送過 Crossref。
- 3.5.0-7 以外的 OJS、OJS 3.6、MySQL 8。
- 自訂佈景主題。更正與撤稿公告使用標準掛鉤 `Templates::Article::Main`，佈景主題拿掉它就不會顯示。
- 版面是否美觀好讀、手機上的操作、螢幕閱讀器。
- 大型檔案（數 GB）與大量文章（數千篇）的實際速度。
- Funding 外掛的資助資料：依其原始碼撰寫，沒有整合測試。
- 繁體中文、韓文介面在真實 OJS 中的顯示：只檢查了文字與參數完整。

## 測試中發現並修正的問題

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
