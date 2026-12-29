# PSG Zenodo Integration for OJS（PSG-OJS-Zenodo）

全景學術出版 Zenodo 自動化整合外掛，由 Panorama Scholarly Group Limited 維護，移植並重構自 PKP 官方的 [pkp/zenodo](https://github.com/pkp/zenodo)。

It reserves a Zenodo DOI for an article before typesetting, writes it to OJS, deposits and publishes the record after the article is published, checks both, and keeps Crossref and Zenodo DOIs strictly apart. English summary below.

## 目前狀態

**1.2.2：新增首次投稿日期路由。** 日期留空維持原行為；需要過渡期政策的期刊應設定生效日期及舊路由，並驗收後才開啟自動化。 每本期刊都從 Sandbox 開始，走完一次並驗收後才能切換到正式的 Zenodo。已測與未測的項目見 [測試報告](docs/TEST_REPORT.md)。

| | |
|---|---|
| OJS | 3.5.0-0 至 3.5.0-7（全部實測）；3.6 尚未發行，不支援 |
| PHP | 8.2 以上（實測 8.3） |
| 資料庫 | MariaDB 10.11、MySQL 8.0 與 8.4、PostgreSQL 16（實測） |
| 授權 | GPL v3，保留 PKP 原始版權聲明 |

## 做什麼

- **DOI 路由**：集團、期刊、欄目、文章四層設定 Crossref、Zenodo、沿用既有、人工或不分配；文章已有的 DOI 永遠優先。
- **預留與回寫**：錄用或進入製作階段時預留 DOI，寫回 OJS，讓 PDF 能先標示。
- **發布與核驗**：文章在 OJS 發表後才發布記錄；核對檔案雜湊、DOI 註冊與解析。
- **異常恢復**：逾時或回寫失敗時先查明 Zenodo 上的實際狀態，不會重複建立記錄。
- **歷史文章**：篩選、預覽、匹配既有記錄、批次存儲、CSV。
- **更正與撤稿**：公告雙向關聯，讀者頁面與 Zenodo 記錄都會顯示。
- **POSI**：可選的唯讀資料介面。

所有自動化預設關閉，環境預設為 Sandbox。

## 文件

| 對象 | 文件 |
|---|---|
| 系統管理員 | [安裝](docs/INSTALLATION_GUIDE.md) · [升級與卸載](docs/UPGRADE_GUIDE.md) · [疑難排解](docs/TROUBLESHOOTING.md) |
| 期刊管理員 | [管理指南](docs/ADMINISTRATOR_GUIDE.md) |
| 編輯與排版 | [編輯指南](docs/EDITOR_GUIDE.md) |
| 開發者 | [API](docs/API.md) · [實施方案](docs/IMPLEMENTATION_PLAN.md) · [進度](docs/PROGRESS.md) · [測試報告](docs/TEST_REPORT.md) |
| 審計 | [官方原始碼](docs/UPSTREAM_AUDIT.md) · [相容性](docs/COMPATIBILITY_MATRIX.md) · [API 能力](docs/API_CAPABILITY_MATRIX.md) · [安全](docs/SECURITY_AUDIT.md) · [官方變更](docs/UPSTREAM_CHANGELOG.md) |
| 政策 | [安全政策](docs/SECURITY_POLICY.md) · [隱私與資料處理](docs/PRIVACY.md) |

## English summary

- Works with **OJS 3.5.0-0 to 3.5.0-7** (all tested). OJS 3.6 has not been released and is not supported.
- **Every journal starts in Zenodo's sandbox and can switch to the real Zenodo only after a complete trial there was accepted.** What has and has not been tested is in the [test report](docs/TEST_REPORT.md).
- Install the package under *Website > Plugins > Upload a new plugin* as a site administrator, enable the plugin, then turn it on for a journal under *Zenodo > Settings*. OJS's scheduled tasks and job queue must be running.
- The interface is in English, Simplified Chinese, Traditional Chinese and Korean.
- Derived from PKP's Zenodo plugin, © Simon Fraser University and John Willinsky, GPL v3. This is not a PKP product.
