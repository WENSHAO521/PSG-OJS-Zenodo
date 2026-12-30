# 升級、停用與卸載

## 升級外掛

1. 備份資料庫。
2. 在「待處理 > 佇列」確認沒有執行中的工作。
3. 外掛清單 > PSG Zenodo > 升級，上傳新的安裝檔。升級後第一次開啟網站時，資料表會自動逐步升級，既有資料保留。
4. 看「系統 > 系統診斷」，資料表應顯示正常。

自 1.2.2.0 起可設定首次投稿生效日期。欄目／期刊／集團原有 DOI 設定不會被自動更改，日期留空與升級前一致。需要過渡政策的期刊須自行填寫生效日期與舊路由，並在 Sandbox 驗收；既有 DOI 和資料庫記錄不會被批次修改。無需新增資料表，日期設定沿用現有政策的 options 欄位。

資料表沒有顯示正常時：重新整理頁面一次，外掛每次開啟都會再試。仍未完成就查看伺服器的 PHP 錯誤日誌，或在伺服器執行 `php lib/pkp/tools/installPluginVersion.php plugins/generic/psgZenodo/version.xml`。已完成的步驟會自動略過。

## 升級 OJS

先看[相容性](COMPATIBILITY_MATRIX.md)。在不認得的 OJS 版本上，外掛會停止介入 OJS，**同時也不再把 Zenodo DOI 擋在 Crossref 之外**，因此升級前請先關閉 Crossref 自動存儲，確認外掛支援新版本後再開啟。

## 停用

停用後 OJS 恢復原本行為，已寫入的 DOI、記錄與稽核資料都保留，重新啟用即可繼續。

> **注意**：停用期間，Zenodo DOI 不再與 Crossref 隔離。OJS 可能把它們列入待存儲清單。請先關閉「自動存儲 DOI」，也不要手動批次存儲。

## 卸載

1. 停用外掛。
2. 先看會移除什麼（不會變更任何內容）：

```
php plugins/generic/psgZenodo/tools/psgzenodo.php uninstall /安全的/備份目錄
```

3. 加上 `--yes` 執行。會先把所有資料表匯出為 CSV（不含權杖），再移除資料表與設定。
4. 在外掛清單刪除外掛。

從外掛清單直接刪除只會移除程式檔，資料表會留在資料庫。無論哪種方式，OJS 中的 DOI 和 Zenodo 上的記錄都不會變更。

## 失敗恢復

外掛造成頁面錯誤時，用資料庫停用後再查原因：

```sql
UPDATE plugin_settings SET setting_value = '0'
WHERE plugin_name = 'psgzenodoplugin' AND setting_name = 'enabled';
```
