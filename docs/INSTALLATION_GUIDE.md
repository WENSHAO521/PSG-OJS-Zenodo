# 安裝指南

## 1. 需求

- OJS 3.5.0-0 至 3.5.0-7（全部實測），建議使用最新的 3.5.0-7。之後的新版本會先顯示「未測試」，且無法切換到正式環境。
- PHP 8.2 以上，擴充套件：curl、fileinfo、hash、intl、json、mbstring、openssl。
- MariaDB／MySQL 或 PostgreSQL。
- 伺服器可對外連線 `zenodo.org`、`sandbox.zenodo.org`、`doi.org`（HTTPS）。
- `config.inc.php` 有 `app_key`（OJS 3.5 安裝時會自動產生）。
- **OJS 排程工作必須運作**，否則重試與核驗不會執行：

```
* * * * * php /path/to/ojs/lib/pkp/tools/scheduler.php run >> /dev/null 2>&1
```

- 背景工作：`[queues] job_runner = On`，或獨立的 `php lib/pkp/tools/jobs.php work`。用 cron 定時執行時要寫 `work --stop-when-empty=1`：3.5.0-6 以前不認得沒有值的 `--stop-when-empty`，程式不會結束。

## 2. 安裝

1. 備份資料庫與檔案目錄。
2. 核對安裝檔：`sha256sum psgZenodo-OJS3.5-0.9.4.0.tar.gz` 的結果要和發行頁寫的 SHA-256 相同。3.5.0-0 至 3.5.0-7 都用這一個檔案。
3. 以**網站管理員**身分進入任一期刊的「網站 > 外掛 > 上傳新外掛」，上傳 `psgZenodo-OJS3.5-0.9.4.0.tar.gz`。
   （或解壓到 `plugins/generic/psgZenodo`，再執行 `php lib/pkp/tools/installPluginVersion.php plugins/generic/psgZenodo/version.xml`。）
4. 檢查環境：

```
php plugins/generic/psgZenodo/tools/psgzenodo.php check
```

5. 在外掛清單啟用。啟用後各期刊仍是關閉的，OJS 行為不變。

## 3. 建議設定（`config.inc.php`）

```
[search]
; 讓系統能在 PDF 中找到 DOI
index[application/pdf] = "/usr/bin/pdftotext -enc UTF-8 -nopgbrk %s - | /usr/bin/tr '[:cntrl:]' ' '"
```

## 4. 權杖放在哪裡

依序採用第一個找到的：

| 方式 | 名稱 |
|---|---|
| 伺服器環境變數（建議） | `PSG_ZENODO_SANDBOX_TOKEN`、`PSG_ZENODO_PRODUCTION_TOKEN`；單一期刊加 `_<期刊 ID>` |
| `config.inc.php` 的 `[psgzenodo]` | `sandbox_token`、`production_token`；單一期刊加 `_<期刊 ID>` |
| 後台「設定 > 連線」頁 | 以 `app_key` 加密後存入資料庫，之後不再顯示 |

權杖在 Zenodo 的 *Applications > Personal access tokens* 建立，需要 `deposit:write` 與 `deposit:actions`。Sandbox 與正式環境是兩個獨立網站，帳號和權杖都要分開申請。

## 5. 只供測試站使用的設定

```
[psgzenodo]
; 允許把測試 DOI 寫入 OJS。正式網站絕不可開啟。
allow_sandbox_doi_writeback = On
; 把 Sandbox 指向模擬伺服器。正式環境的位址無法變更。
sandbox_api_base = "http://127.0.0.1:8099/api/"
```

接著請看[管理指南](ADMINISTRATOR_GUIDE.md)。
