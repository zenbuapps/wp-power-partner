# Power Partner — AI Agent 開發指引

**Last Updated:** 2026-10-19
**Plugin Version:** 3.5.4（工作樹含尚未發版的 3.5.5 憑證外洩 hotfix 與 3.6.0 `Domains\Cloud`）
**Namespace:** `J7\PowerPartner`

---

## 外掛功能

Power Partner 是 WordPress 外掛，讓網站擁有者能以 WooCommerce 訂閱商品形式**銷售 WordPress 網站模板**。客戶購買訂閱後：

1. 自動從模板建立 WordPress 網站（透過 WPCD 舊架構或 PowerCloud 新架構後端）
2. 使用可設定的 HTML Email 模板（`##TOKEN##` 替換格式）將帳密寄給客戶
3. 訂閱失敗時，N 天後自動停用已建立的網站
4. 訂閱恢復時，自動重新啟用網站
5. 同時建立授權碼（Power Shop、Power Course 等）並寄送給客戶

---

## 技術棧

| 層級 | 技術 |
|---|---|
| PHP | PHP >= 8.1, `declare(strict_types=1)` |
| PHP 依賴 | Composer PSR-4（`kucrut/vite-for-wp`, `j7-dev/wp-plugin-trait`） |
| WP 整合 | WooCommerce >= 7.6, Woo Subscriptions >= 5.9, Powerhouse >= 3.3.23 |
| 非同步 | ActionScheduler（WooCommerce 內建） |
| 前端建置 | Vite + `@kucrut/vite-for-wp` |
| 前端框架 | React 18 (TSX), Ant Design 5, Jotai, TanStack Query v5, Refine |
| HTTP | Axios (JS), `wp_remote_*` (PHP) |
| 樣式 | Tailwind CSS, Ant Design CSS-in-JS (`@ant-design/cssinjs`) |
| 代碼品質 | PHPStan, PHPCS (WPCS), ESLint, Prettier |

---

## 專案結構

```
power-partner/
├── plugin.php                      # 外掛入口、版本、必要外掛、啟用 hook
├── inc/classes/
│   ├── Bootstrap.php               # 編排器 singleton — 初始化所有子類別
│   ├── Order.php                   # WC 訂單管理欄位 + metabox
│   ├── ShopSubscription.php        # shop_subscription meta（pp_linked_site_ids）
│   ├── Shortcode.php               # [power_partner_current_user_site_list]
│   ├── Admin/Menu/Setting.php      # 管理頁面 HTML 掛載點
│   ├── Api/
│   │   ├── Main.php                # 核心 REST endpoints
│   │   ├── Connect.php             # partner-id + account-info（manage_options）endpoints
│   │   ├── Fetch.php               # Abstract: WPCD API（舊架構），經 CloudClient 發送
│   │   ├── FetchPowerCloud.php     # Abstract: PowerCloud API（新架構）
│   │   └── User.php                # 客戶搜尋 endpoints
│   ├── Domains/
│   │   ├── Cloud/                                   # CloudServer 連線（v3.6.0）
│   │   │   ├── Services/CloudClient.php             # 呼叫 CloudServer 的唯一出口（dealer/legacy/none）
│   │   │   ├── Services/CredentialStore.php         # sodium 加密存放專屬密碼 / legacy 帳密
│   │   │   ├── Services/ConnectionService.php       # status / connect / disconnect / exchange
│   │   │   ├── Core/ConnectionApi.php               # GET/POST/DELETE /connection
│   │   │   ├── Core/ProxyApi.php                    # /cloud/*：瀏覽器 → 本站 → CloudServer
│   │   │   ├── Core/Migration.php                   # AS 每日自動換專屬密碼
│   │   │   ├── Core/Notices.php                     # 需重新登入時的 admin notice
│   │   │   └── Shared/{Arr,RawResponse}.php
│   │   ├── PowerCloud/                              # 前台客戶的 PowerCloud 站台：瀏覽器不持有 API key
│   │   │   ├── Core/CustomerSiteApi.php             # /powercloud/sites：瀏覽器 → 本站 → PowerCloud
│   │   │   └── Services/CustomerSites.php           # 站台歸屬判斷、客戶可見欄位
│   │   ├── Email/Core/SubscriptionEmailHooks.php    # 訂閱生命週期 → 排程發信
│   │   ├── Site/Core/DisableHooks.php               # 訂閱失敗 → 停用/恢復網站
│   │   ├── Site/Services/SiteState,SiteHost,SiteDisabler,SiteStarter,SiteRecovery  # 停用與重新打開（常見陷阱 50）
│   │   ├── LC/Core/LifeCycle.php                    # 授權碼 建立/停用/恢復
│   │   └── Settings/Core/WatchSettingHooks.php      # 設定變更時重新排程
│   ├── Product/
│   │   ├── SiteSync.php            # INITIAL_PAYMENT_COMPLETE 觸發開站
│   │   └── DataTabs/LinkedSites.php  # 商品欄位: host_type, template, plan
│   └── Utils/
│       ├── Base.php                # 環境 API 設定、常數、mail_to；寫死的共用憑證（只剩 legacy fallback 用途）
│       └── Token.php               # ##TOKEN## 替換
├── js/src/
│   ├── main.tsx                    # 入口: 掛載 App1 (admin) + App2 (frontend)；開機清除 localStorage 舊帳密
│   ├── pages/AdminApp/             # Dashboard tabs + Login + MigrationAlert
│   ├── pages/UserApp/              # 客戶網站列表 + 授權碼
│   └── api/                        # Axios 實例 + CRUD resource helpers；cloudAxios 打本站 proxy，nonce.tsx 負責 nonce 換新重送
├── spec/                           # 規格文件
├── tests/e2e/                      # Playwright E2E 測試
└── release/                        # release-it 設定和腳本
```

---

## 雙主機後端

| `host_type` 值 | 類別 | API base | 認證 |
|---|---|---|---|
| `powercloud` *（預設）* | `Api\FetchPowerCloud` | `https://api.wpsite.pro` | `X-API-Key` header |
| `wpcd` | `Api\Fetch` | `https://cloud.luke.cafe` | HTTP Basic Auth，一律經 `Domains\Cloud\Services\CloudClient`：經銷商專屬應用程式密碼（dealer）優先、共用帳號（legacy）fallback，見下節 |

PowerCloud API key 儲存方式:
- 正本: option `power_partner_powercloud_api_key`（`autoload=no`），一律經 `Api\PowerCloudApiKey` 讀寫（issue #36：transient 會被清快取／搬站刪掉，每日計費推送因此在 `no_api_key` 無聲中止兩個多月）
- 降版鏡像: transient `power_partner_powercloud_api_key`（無 TTL）。`set()` 同時寫入，讓外掛降回舊版仍讀得到；被清掉時 `get()` 從 option 補回；與 option 不同時（只有降版期間舊版重新認證才會發生）以 transient 為準並同步回 option
- Per-user 舊版: transient `power_partner_powercloud_api_key_{user_id}`（無 TTL）。option 與全域 transient 都沒有時，`get($user_id)` 才搬進 option；`delete()` 會清掉所有管理員的
- `FetchPowerCloud::get_powercloud_api_key()` 只是轉呼叫 `PowerCloudApiKey::get()`；`Main::POWERCLOUD_API_KEY_TRANSIENT_KEY` 已 `@deprecated`，新程式不可直接 `get_transient` / `set_transient` 它
- key 已遺失（transient 被清、也沒有 option）的站沒有東西可搬，經銷商要到後台「新架構權限」tab 重新認證一次
- ⛔ 只有 wp-admin 的管理員拿得到，前台一律走 `/power-partner/powercloud/sites`（常見陷阱 40）

## CloudServer 連線（`Domains\Cloud`，v3.6.0）

「CloudServer」= cloud.luke.cafe 上的 power-partner-server 外掛（`/wp-json/power-partner-server/`）。**不論 `host_type`**，開站（WPCD）、停用/啟用、模板列表、每日計費推送、授權碼全部打它。原本所有站共用一組寫死在 `Utils\Base::set_api_auth` 的 `powerpartner` 帳密，並經 `wp_localize_script` 的 `t` 輸出到每個前台頁面而外洩；現在改成每位經銷商一把專屬應用程式密碼，由本站 PHP 保管，瀏覽器不碰。**最高原則：漸進、向後相容——任何一版更新後都不能 403 或功能中斷**，所以共用帳號保留作 fallback。

> ⚠️ **部署順序：本版（3.6.0）必須在 power-partner-server #23 部署之後才發版。** 3.6.0 把經銷商真實密碼的驗證改由本站主機送出；舊版 CloudServer 在 cloud.luke.cafe 的 Fluent Security 封鎖 IP 時，回的訊息與「密碼錯誤」相同，而且共用帳號請求也走 `wp_authenticate()`，IP 一被封鎖，同主機所有站的 API 全部 401。#23 把「不是帳密錯誤的驗證失敗」分開回覆：Fluent 封鎖 IP、限流回 429（本站據此冷卻、不誤判帳密失效）；驗證碼、2FA 回 403 `login_challenge`（本站永久停止自動送出，見常見陷阱 39）。這是本 PR 唯一的部署先後限制，其餘情況（CloudServer 尚無 `v3/connect` 等）client 照樣向後相容。

| 認證模式 | 條件 | Authorization |
|---|---|---|
| `dealer` | `CredentialStore::get_dealer()` 有值，且最近 1 小時（`DEALER_RETRY_AFTER`）沒被 CloudServer 以憑證類錯誤拒絕；**共用帳號已被停用（`power_partner_cloud_legacy_state` 的 `disabled_at`）時一律 dealer** | 專屬帳號 + 專屬應用程式密碼（Basic） |
| `legacy` | 尚未取得專屬密碼、或被標記失效 | `Bootstrap` 上的共用帳號（Basic） |
| `none` | 僅 `v3/connect` | 不帶 |

- `CloudClient::request()` 每次自動選模式；dealer 收到 `CREDENTIAL_REJECTED_CODES` 的 401/403 → `CredentialStore::mark_dealer_invalid()` + **當次改用 legacy 重送**。legacy 也回「共用帳號已停用」（`LEGACY_DISABLED_CODES`：`legacy_auth_disabled`，或根除後 core 回的 `incorrect_password`）時，記在 `power_partner_cloud_legacy_state`、回傳 dealer 的原始錯誤，**之後仍先試 dealer**（不會「1 小時內全走 legacy」而整站斷線）；暫走 legacy 期間遇到共用帳號停用，當次改回 dealer。dealer 請求成功時自動清除失效標記。`license-codes/recover` / `expire` 的 `not_owner` 窄例外在共用帳號已停用時不重送（也不讓 legacy 的 401 蓋掉原始 403），訂單備註才看得到真正原因。要指定模式、不要 fallback 時用 `request_with_mode()`。
- `ConnectionService`：`status()`（dealer 打 `GET v3/identity`；否則解出 legacy 帳密打 `POST identity`）、`connect()`、`disconnect()`、`exchange()`（打 `POST v3/connect`）。`connect()` 先試 `v3/connect`；CloudServer 尚無此路由（404 `rest_no_route`）、帳號 `not_eligible`、或暫時錯誤 → **退回舊流程** `POST identity`，成功後以 sodium 加密保存帳密並標記 migration `pending`（不符資格標 `failed`）。帳密錯誤（401）/ 429 → 直接失敗，**不動既存憑證**。
- `Migration`（ActionScheduler 每日）：有 legacy 帳密、沒有專屬密碼 → 打 `v3/connect`。成功即刪 legacy 帳密；404 / 429 / 5xx / 連線錯誤 → 明天再試；401（帳密錯）與 `not_eligible` → 標 `failed` 停止重試（重試會觸發 CloudServer 鎖帳號），由 `Notices` 提示重新登入，期間維持 legacy 運作。換到的帳號（identity `user_id`）與本站 `power_partner_partner_id` 不一致 → **不保存**、以那把密碼盡力打 `DELETE v3/connect` 撤銷、標 `failed`（reason `partner_mismatch`）、保留 legacy 帳密並提示「本站綁定的經銷商與登入帳號不同，請重新登入」——保存的話之後每個請求都是 `partner_mismatch`（刻意不 fallback），整站斷線。手動 `connect()` 不比對，以登入者為準並覆寫 partner_id。
- 回應格式刻意與舊版 cloud `POST identity` 相同（HTTP 200 包著 body 的 `status` / `message` / `data`），另加 `connection: {mode, migration, message}`，AdminApp 讀 identity 的程式不必改。
- 憑證存放見 WordPress Options 的 `power_partner_cloud_*`。**不寄任何信**：異常只寫 log（`Plugin::logger`）或顯示 wp-admin notice。

---

## WordPress Options

| Key | Type | Description |
|---|---|---|
| `power_partner_settings` | array | `{power_partner_disable_site_after_n_days: int, emails: Email[]}` |
| `power_partner_partner_id` | string | cloud.luke.cafe 的 Partner ID |
| `power_partner_powercloud_api_key` | string | PowerCloud API key 正本，`autoload=no`（issue #36）。經 `Api\PowerCloudApiKey` 讀寫；同名 transient 是給降版用的鏡像，見「雙主機後端」 |
| `power_partner_account_info` | string | **舊格式**：v3.5.x 以前前端以 CryptoJS + 公開 passphrase（`Plugin::$kebab`）加密存放的經銷商 cloud.luke.cafe 帳密，任何人都解得開。新版程式不再產生；`CredentialStore::get_legacy_account()` 在新格式不存在時退而解密它（自行實作 EVP_BytesToKey，不依賴 Powerhouse vendor）；換成新格式（`save_legacy_account()`）或登出時刪除。`POST /partner-id` 仍接受 `encrypted_account_info` 並寫入此 option，純為舊版 AdminApp 相容 |
| `power_partner_cloud_dealer_credentials` | string | 經銷商專屬應用程式密碼（`user_login` / `app_password` / `uuid` / `partner_id`）。sodium secretbox 密文，金鑰由 `wp_salt('auth')` + `wp_salt('secure_auth')` 衍生並**綁定 host**，`autoload=no`。salts 重產解不開、或 host 不符（模板站被 clone）一律視為「未連線」+ log，不 fatal。⛔ 不可 localize、不可進任何 REST 回應 |
| `power_partner_cloud_legacy_account` | string | 經銷商登入帳密 `{email, password}`，加密方式同上。**只在換不到專屬密碼時存在**（CloudServer 尚無 `v3/connect`、不符資格、遷移尚未完成），供 legacy 模式的 `POST identity`、`logs/{id}/detail` 與自動遷移使用；換到專屬密碼後刪除 |
| `power_partner_cloud_dealer_invalid` | array | `{reason, at}`：專屬密碼被 CloudServer 以憑證類錯誤拒絕的標記，`autoload=no`。1 小時內 `CloudClient` 改走 legacy（共用帳號已停用時除外）、`Notices` 顯示請重新登入；`save_dealer()` / `delete_dealer()`、或專屬密碼再次被接受時清除。**不刪專屬密碼本身**——可能只是 CloudServer 暫時異常 |
| `power_partner_cloud_legacy_state` | array | `{disabled_at, reason, ok_at}`，`autoload=no`，各欄位 1 小時內最多寫一次。`disabled_at`：共用帳號已被 CloudServer 停用或撤銷（試關回 `legacy_auth_disabled`；根除後 core 回 `incorrect_password`）——有值時 `CloudClient` 一律先用專屬密碼、`status()` 不再打 `POST identity`、notice 改說「雲端連線已中斷」，共用帳號請求再次成功時立即清除。`ok_at`：最近一次共用帳號請求成功——**只有 24 小時內成功過（`legacy_ok_recently()`），notice 才可以說「目前功能不受影響」** |
| `power_partner_cloud_legacy_account_rejected` | array | `{reason, at}`：本站保存的經銷商登入帳密已被 CloudServer **明確**回覆「帳密錯誤」（identity 的 body `status 500` + `email or password invalid`、`v3/connect` 401、點數明細 401；**任何 429 都不算**），`autoload=no`。**24 小時後自動過期**（`LEGACY_REJECTED_TTL`），過期後允許再送一次，失敗就再標記 24 小時——舊版 CloudServer 在 IP 被封鎖時回的訊息與密碼錯誤相同，誤判要能自己恢復。**例外：reason `login_challenge`（帳號需要驗證碼 / 2FA）不過期，只有手動登入成功才清除**（見常見陷阱 39）。有效期間 `status()` / 點數明細 / `Migration` **都不再送出這組帳密**，AdminApp 顯示登入畫面並提示原因；重試成功、`save_legacy_account()` / `delete_legacy_account()`（重新登入、換到專屬密碼、登出）時清除。見常見陷阱 38 |
| `power_partner_cloud_real_password_gate` | array | `{failures: int[], cooldown_until}`，`autoload=no`：本站唯一的真實密碼閘門（`ConnectionService::send_with_real_password()`）。滑動 30 分鐘內帳密失敗 2 次（`REAL_PASSWORD_MAX_FAILURES`）就不再送出；收到任何 429 後 30 分鐘（`REAL_PASSWORD_COOLDOWN`）完全不送。`connect()`（v3/connect 與退回的 identity 各算一次）、`status()`、`Migration`、點數明細、proxy `identity` 全部經過它；手動登入被擋時回「登入嘗試過於頻繁，請 30 分鐘後再試」。成功**不清除**先前的失敗（Fluent 也不會） |
| `power_partner_cloud_migration` | array | `{status: done\|pending\|failed\|none, reason, at, since}` 自動遷移狀態，`autoload=no`。`reason` 是 `ConnectionService::EXCHANGE_*` 常數。`since` 是連續停在 pending 的起點：每日重試失敗不重設、手動重新登入才重新起算；滿 3 天（`MIGRATION_STUCK_AFTER`）提示經銷商重新登入 |
| `power_partner_cloud_installation` | array | `{id: uuid4, host}` 本站安裝識別，`autoload=no`。送給 `v3/connect`，讓 CloudServer 只撤銷「這個站」的那把專屬密碼；host 變更（被 clone）時重新產生，避免複製站撤銷到原站的密碼 |
| `power_partner_compatibility_scheduled` | string | 已跑過相容設定的版本號。⚠️ constructor 在版本不同時會先 `delete_option()`，所以 `compatibility()` 裡讀到的 `$previous_version` 永遠是 `'0.0.1'`——`version_compare('3.1.0')` 區塊事實上每次升版都會執行 |
| `power_partner_issue22_backfilled` | string | issue #22 一次性補排的守門（值為當時版本號）。**不可改用 `$previous_version` 判斷**，理由同上。⚠️ **必須等 `as_enqueue_async_action()` 回傳非 0 才寫入**——AS 未初始化時它回 0 且不排任何東西，而 `compatibility()` 也綁在 `upgrader_process_complete`（同步 wp-admin request）上；先寫旗標會讓補排永久跳過（旗標無清除路徑、後台無手動入口）。防重複排程改由 `as_has_scheduled_action()` 負責 |
| `power_partner_billing_pushed_dates` | array | `{"{partner_id}:{billing_date}": unix_timestamp}`，`autoload=no`，最多 10 筆（`DailyBillingCron::PUSHED_DATES_KEEP`）。issue #32：此業務日已推送成功（HTTP 2xx，含接收端回 `already_deducted`）的標記，同日再觸發時不抓清單也不推送，回 reason `already_pushed`。**只在成功後才寫**，失敗時不可寫（否則重試全被略過、當天收不到錢）。只是省請求，扣點的冪等保證仍在接收端（`DailyBilling::deduct_with_transaction`）；併發觸發可能同時通過檢查。要對同一天強制重推時，刪掉對應的 key |
| `pp_site_sync_lock_{order_id}` | string | issue #24 開站併發鎖，`autoload=no`。值的格式是 `{unix_timestamp}:{隨機}`——前半供逾時判定，後半是持有者身分，讓釋放能做條件式刪除。正常路徑由 `try/finally` 清除，fatal/OOM 留下的殘鎖由逾時接管機制回收 |

## WordPress Transients

| Key | TTL | Description |
|---|---|---|
| `power_partner_allowed_template_options` | 成功：無 TTL；失敗：5 分鐘 | WPCD 模板列表 `{id: title}`（由 `POST /partner-id`、登入、「清除快取」維護）。抓取失敗時寫**空陣列**的負面快取（`Fetch::ALLOWED_TEMPLATE_OPTIONS_FAILURE_TTL`），見常見陷阱 33 |
| `power_partner_allowed_template_options_powercloud` | 7 天 | PowerCloud 模板列表 `{id: domain}` |
| `power_partner_open_site_plan_options_powercloud` | 7 天 | PowerCloud 方案列表 `{id: name-price}` |
| `power_partner_powercloud_api_key` | 永久 | PowerCloud API key 的降版鏡像（正本是同名 option，issue #36） |
| `power_partner_powercloud_api_key_{user_id}` | 永久 | Per-user PowerCloud API key（舊版，只供搬遷讀取） |

## Post Meta

| Key | Post type | Notes |
|---|---|---|
| `pp_linked_site_ids` | `shop_subscription` | **Multi-value** — 使用 `ShopSubscription::get_linked_site_ids()` |
| `pp_create_site_responses` | `shop_order` | JSON: 開站 API 回應 |
| `_pp_create_site_responses_item` | order item | JSON: 逐項開站回應 |
| `pp_linked_site_ids_cleared` | `shop_subscription` | `'1'`：網站綁定已被明確清空（改綁走、解除綁定、後台清空），再次綁定時刪除。有此標記時停用網站不退回讀原始開站紀錄（見常見陷阱 44） |
| `pp_unlinked_site_ids` | `shop_subscription` | Multi-value：曾綁定、後來解除的網站 id，由 `update_linked_site_ids()` 維護，再次綁定時移除。用來在停用排程的備註列出需手動處理的網站，以及判斷「同單的另一筆已放棄這個網站」。⛔ 不可只憑它停用網站 |
| `_pp_disable_site_state_{site_id}` | `shop_subscription` | 停用該網站、恢復後重新打開的進度 `{step, failures, reason, next_at, request_id, sent_at, seen_at, error, was_open, is_ours}`，`step` 為 `pending` / `verifying` / `retrying` / `failed` / `done` / `starting` / `start_failed`；`is_ours` 代表網站確定是因這次訂閱結束而停的，恢復時才可自動打開。一律經 `SiteState` 讀寫（見常見陷阱 50） |
| `is_power_partner_site_sync` | `shop_subscription` | `'1'` 標記為 PP 訂閱 |
| `lc_id` | `shop_subscription` | Multi-value: 授權碼 IDs。一律經 `LC\Services\SubscriptionLicenseCodes` 讀取（見常見陷阱 43） |
| `email_payloads_tmp` | `shop_subscription` | 暫存: 延遲發信後刪除。FIFO 佇列，payload 內含兩個內部欄位 `_pp_send_attempts`（重試計數）與 `_pp_sent_email_keys`（已寄達的 email **key**），寄信前都會從 tokens 剝掉（見常見陷阱 18） |
| `pp_site_url` | `shop_subscription` | 站台網址（含 scheme）。issue #23：網域在兩種架構下都**不存在於開站 API 回應**——PowerCloud 是 `FetchPowerCloud::site_sync()` 本地生成的 `$namespace.'.wpsite.pro'`（原本只在一次性的 `email_payloads_tmp`，寄完信就刪）、WPCD 要等 `/customer-notification` 回調帶回。兩條路徑各自寫入此 meta，`##URL##` 只讀它。**第一個站先寫、之後不覆蓋** |
| `_pp_site_sync_completed_at` | order item | issue #24 冪等鍵：此項目開站成功的 unix timestamp。**只在 HTTP 2xx 才寫入**，讓開站失敗後的合法重試不被誤擋。綁在 item 而非訂閱——WPCD 的 `pp_linked_site_ids` 要等非同步回調才寫、一張訂單多商品各開一站是合法的、且該 meta 會被後台與兩個 REST 回調改動。⚠️ 綁定站台的條件比這個**多一項**（回應要真的帶回 `websiteId`），2xx 但缺 id 時旗標照落、綁定做不了，見常見陷阱 23 |
| `power_partner_host_type` | product/variation | `'powercloud'` 或 `'wpcd'` |
| `power_partner_host_position` | product/variation | 區域: `jp`, `tw`, `us_west`, `uk_london`, `sg`, `hk`, `canada` |
| `power_partner_linked_site` | product/variation | 模板站 ID |
| `power_partner_open_site_plan` | product/variation | PowerCloud 方案 ID |

---

## REST API Routes

**Namespace:** `power-partner` → `/wp-json/power-partner/`

| Method | Route | Auth | Description |
|---|---|---|---|
| POST | `/customer-notification` | IP whitelist | WPCD 回調：寄信通知客戶帳密 |
| POST | `/link-site` | IP whitelist | 綁定 site ID 到訂閱 |
| POST | `/manual-site-sync` | `manage_options` | 手動開站 |
| POST | `/clear-template-sites-cache` | `manage_options` | 清除模板/方案 transients |
| POST | `/send-site-credentials-email` | `manage_options` | 手動寄送帳密 Email |
| GET | `/emails` | `manage_options` | 取得 Email 模板 |
| POST | `/emails` | `manage_options` | 儲存 Email 模板 *(deprecated → 用 /settings)* |
| GET | `/subscriptions` | `manage_options` | 列出用戶的訂閱 |
| POST | `/change-subscription` | `manage_options` | 重新綁定 site IDs |
| GET | `/apps` | 已登入 | 查詢 site IDs 對應的訂閱 |
| POST | `/settings` | `manage_options` | 儲存 `power_partner_settings` |
| POST | `/powercloud-api-key` | `manage_options` | 儲存 PowerCloud API key |
| GET | `/partner-id` | 已登入 | 取得 partner ID |
| POST | `/partner-id` | `manage_options` | 設定 partner ID + 更新模板快取（新版 AdminApp 改走 `/connection`，不再呼叫） |
| DELETE | `/partner-id` | `manage_options` | 移除 partner ID + 清除快取 |
| GET | `/account-info` | `manage_options` | 取得**舊格式**加密帳號資訊（3.5.5 起不再 public：密文是經銷商真實帳密、passphrase 公開；新版 AdminApp 不呼叫） |
| GET | `/connection` | `manage_options` | 連線狀態 + 經銷商身分 `{status, message, data, connection: {mode, migration, message}}`；未連線回 HTTP 200 包 `{status: 401, connection: {mode: 'none'}}` |
| POST | `/connection` | `manage_options` | `{email, password}` 登入：先試 `v3/connect`，不支援/不符資格退回舊 `POST identity`。帳密錯誤也回 HTTP 200，失敗看 body 的 `status`；回應帶 `Cache-Control: no-store` |
| DELETE | `/connection` | `manage_options` | 登出：盡力呼叫 `DELETE v3/connect` 撤銷專屬密碼，再清除本地專屬密碼、legacy 帳密、partner_id、migration、模板快取 |
| GET/POST/DELETE | `/cloud/*` | admin 或已登入 | 瀏覽器 → 本站 → CloudServer 的轉送層，逐條宣告，見下表 |
| GET | `/powercloud/sites` | 已登入 | 當前使用者的 PowerCloud 站台（只含 `CustomerSites::PUBLIC_FIELDS`），見常見陷阱 40 |
| POST | `/powercloud/sites/{id}/start`、`/stop` | 已登入 | 啟動 / 停止自己的站台，不是自己的回 403 `not_owner` |
| POST | `/powercloud/sites/{id}/domain` | 已登入 | `{domain}` 變更自己站台的網域，格式不合法回 400 `invalid_domain`。成功回 `{success, request_id}`，只代表已排進佇列，結果看站台列表的 `domainChange`（常見陷阱 46） |
| POST | `/powercloud/sites/{id}/domain-check` | 已登入 | `{domain}` 換網域前檢查自己站台的新網域指到哪裡，回 `{records: {a}, expectedIp, available}`。每人 10 分鐘 10 次，超過回 429；查不到結果回 502（常見陷阱 48） |
| POST | `/powercloud/sites/{id}/domain-failure/dismiss` | 已登入 | 關閉自己站台的「網域變更失敗」提示 |
| GET | `/site-subscriptions` | `manage_options` | `site_ids[]`（最多 100 個）對應的訂閱：`{subscriptions, active, ended, disable_at, progress}`，`progress` 是未完成的停用或重新打開 `{step, reason, next_at}`；訂閱有效卻留著停用進度時 `step` 是 `restored`（會再確認）或 `stopped`（本站停的，不會自動打開），以網站 id 為 key（常見陷阱 49） |
| POST | `/site-disable-retry/cancel` | `manage_options` | `{site_id}` 取消這個網站的自動停用與自動打開，後台啟用或停止新架構網站前呼叫；回 `token`（1 小時有效）供啟用失敗時還原（常見陷阱 50） |
| POST | `/site-disable-retry/restore` | `manage_options` | `{site_id, token, reason, rejected}` 後台啟用失敗後呼叫：留訂單備註，並恢復取消前的自動處理。`rejected` 只有主機端明確拒絕（4xx）才是 true（常見陷阱 50） |
| GET | `/ended-sites` | `manage_options` | 綁定的訂閱全部已結束、且不在寬限期內的網站 id；查詢失敗回 500 |
| GET | `/customers-by-search` | `manage_options` | 搜尋用戶 |
| GET | `/customers` | 已登入（`is_user_logged_in`） | 以 ID 陣列查詢用戶。3.5.5 起不再 public；非管理員只能查自己，範圍不含自己時回空陣列（見常見陷阱 32） |

### `/cloud/*` 轉送路由（`ProxyApi::ROUTES`）

路徑 = `/wp-json/power-partner/cloud/<path>` → 轉送到 `{base_url}/wp-json/power-partner-server/<path>`。audience：**admin** = `manage_options`（AdminApp）；**customer** = `is_user_logged_in`（前台 UserApp，管理員也可呼叫）。

| Method | `<path>` | Audience | 由 PHP 覆寫為 partner_id 的身分參數 |
|---|---|---|---|
| POST | `identity` | admin | — |
| GET | `apps` | customer | `user_id` |
| GET | `logs` | admin | `user_id` |
| POST | `logs/{log_id}/detail` | admin | —（legacy 模式由 PHP 補經銷商帳密，dealer 模式不帶） |
| GET | `license-codes` | customer | `author` |
| POST | `license-codes` | admin | `post_author` |
| GET | `license-codes/products` | admin | `user_id` |
| POST | `license-codes/release` | customer | —（先確認授權碼歸屬） |
| POST | `v2/change-customer` | admin | `partner_id` |
| POST | `v2/toggle-site` | admin | `partner_id` |
| POST | `change-domain` | customer | —（先確認站台歸屬） |
| POST | `toggle-ssl` | customer | —（先確認站台歸屬） |

- 上游 status 與 JSON body **原樣回傳**，前端 `res.data` 與舊版直連時相同；CSV 以 `Shared\RawResponse` 在 `rest_pre_serve_request` 原文輸出，只轉送 `Content-Type` 與過濾過的 `Content-Disposition`。
- 本站沒有 partner_id → 409 `pp_not_connected`；上游連不上 → 502 `pp_upstream_unavailable`；上游回應不是 JSON → `pp_invalid_upstream_response`。
- 非管理員存取 `apps` / `license-codes` / `license-codes/release` / `change-domain` / `toggle-ssl` 時，`customer_id` 強制為 `get_current_user_id()`；`change-domain` / `toggle-ssl` 另外先向 CloudServer 確認 body 的 `id` 屬於自己、`license-codes/release` 先以 `GET license-codes?author=<partner>&customer_id=<自己>&posts_per_page=-1` 確認 body 的 `ids` **每一個**都屬於自己，否則 403 `not_owner`（見常見陷阱 31）。

**IP Whitelist** (`/customer-notification`, `/link-site`):
- 固定: `103.153.176.121`, `199.99.88.1`, `163.61.60.80`
- 私有範圍: `10.x.x.x`, `172.16-31.x.x`, `192.168.x.x`
- 舊版範圍: `61.220.44.0-61.220.44.10`
- `local` / `staging` 環境跳過檢查

---

## 自訂 Actions

| Action | Args | 時機 |
|---|---|---|
| `pp_site_sync_by_subscription` | `$subscription` | 開站成功後（所有後端）。**純公開擴充點，PP 內部已無監聽者**——issue #21 移除了原本掛在此的 `site_sync` 信排程 |
| `pp_after_site_sync` | `$response_obj` | WPCD API 回應後 |
| `pp_after_site_sync_powercloud` | `$response_obj, $props` | PowerCloud API 回應後 |
| `pp_linked_site_ids_updated` | `$subscription, $new_ids, $old_ids` | `pp_linked_site_ids` **真的變更**後（四個寫入點共同收斂：PowerCloud 開站 201 / WPCD `/customer-notification` / WPCD `/link-site` / 後台手動編輯）。無變更時不 fire。**監聽者必須自吞例外**——PowerCloud 路徑是在 `site_sync_by_subscription()` 的 try/catch 內、且在 `email_payloads_tmp` 寫入之前同步呼叫，往上拋會被誤記成「網站建立失敗」並殺掉開站通知信。⛔ **不可拿來假造事件**：`Compatibility` 的一次性補排改為直接呼叫 `SubscriptionEmailHooks::backfill_subscription_emails()`，不 fire 這個 hook——否則升級時會對站上每一筆訂閱各送出一次「綁定變更了」的假事件給第三方監聽者 |

**ActionScheduler hooks（本外掛自有）**

| Hook | Args | 用途 |
|---|---|---|
| `pp_site_sync_retry_after_lock` | `subscription_id` | issue #24：搶不到開站鎖時排一次延後重試（`timeout + 60` 秒後）。真正決定要不要重開的是 item 上的冪等旗標。⛔ **去重必須用 `as_has_scheduled_action($hook, $args)`，不可用 `as_schedule_single_action()` 的 `$unique`**——AS 的 unique 判斷（`ActionScheduler_DBStore::build_where_clause_for_insert`）只比對 `hook` + `group_id`，args 完全不進 WHERE；group 留空即 `group_id = 0`，等於「全站只允許一個」，訂閱 A 等重試期間訂閱 B 的重試會被靜默丟棄（回 0 且無人檢查回傳值），B 的客戶付了錢永遠沒有站 |
| `power_partner/3.7.0/site/disable_retry` | `{subscription_id, site_id}` | issue #62：停用中斷後接手、確認停用結果與失敗重試（30 分、2 小時、8 小時、1 天、3 天），以及恢復後重新打開的確認與重試，見常見陷阱 50 |
| `power_partner/3.7.0/site/recover_retries` | `{is_stopping, after_id}` | issue #62：`SiteRecovery` 補排遺失的 `disable_retry`。啟用外掛、版本變更、每日計費排程時各排一次（已有就不排），每批 50 筆、先處理訂閱仍有效的 |
| `power_partner_issue22_backfill_batch` | `page` | issue #22：一次性補排的分批處理，每批 50 筆，處理滿一批就排下一頁。handler 必須綁在 `Compatibility::__construct()` 的 early return **之前**，否則第二批之後找不到 callback |
| `power_partner_compatibility_scheduler` | — | 相容設定的非同步入口 |
| `power_partner/3.6.0/cloud/migrate` | — | `Cloud\Core\Migration::run()`：每日（`DAY_IN_SECONDS`）recurring，把 legacy 帳密換成經銷商專屬應用程式密碼。`init` 時若 `needs_migration()` 且未排程 → 排 `time() + 300` 首次執行；不需遷移（已有有效專屬密碼 / 沒有 legacy 帳密 / 已標 `failed`）時 `as_unschedule_all_actions()` 自動移除。不寄信，結果寫 `power_partner_cloud_migration` + log |
| `powerhouse_delay_send_email` | `to`, `subscription_id` | PowerCloud 開站後 240 秒寄帳密；寄送失敗時也用它排 `EMAIL_RETRY_DELAY` 後的重試。**hook 名不屬於本外掛命名空間，改 args 會動到跨 plugin 合約** |

---

## Email 系統

### Email DTO 欄位

```
string $key, $enabled, $subject, $body, $action_name, $days, $operator; bool $unique
```

### action_name 值

| 值 | 發送時機 |
|---|---|
| `site_sync` | 開站完成後。**只由帶完整站台 payload 的兩條路徑寄出**：PowerCloud 走 `SiteSync::send_email()`（讀 `email_payloads_tmp`，延遲 240 秒）、WPCD 走 `/customer-notification` 回調。**不再由 `pp_site_sync_by_subscription` 排程**（issue #21：該路徑的 tokens 只有 order + subscription，拿不到站台變數，會寄出滿是 `##XXX##` 的半成品且比正確的那封先到）。`send_mail()` 的 `REQUIRED_SITE_TOKENS` 防呆若把「所有」模板都擋下（一封都沒寄成功），會另外寄一封告警到站台 `admin_email` 通知經銷商——否則客戶收不到帳密而沒有任何人知道（見常見陷阱 22） |
| `subscription_failed` | 訂閱進入 on-hold（待處理/催繳階段），寄送當下仍須為 on-hold 才會真的寄出；回到 active 或進入 cancelled/expired 時取消排程 |
| `subscription_success` | 訂閱從 on-hold（待處理）/ pending-cancel（待取消）/ cancelled / expired 恢復為 active 時觸發（**不含** pending → active 首次付款）；每次成功續訂寄一封；10 分鐘緩衝 + 寄送當下須仍為 active；離開 active 時自動取消未寄成功信（issue #16） |
| `end` | 訂閱進入 cancelled/expired（已取消/已過期），寄送當下仍須為 cancelled/expired |
| `trial_end` / `next_payment` | 訂閱里程碑時。`next_payment`（即將扣款）在訂閱進入 pending-cancel/cancelled/expired 時取消排程，且寄送當下複查狀態：pending-cancel/cancelled/expired 不寄（期末不再扣款，修復見 commit 4d3763c；註：該 commit 訊息誤引 "issue #20"，實際無對應 issue——#20 是 customer_cancelled feature） |
| `watch_trial_end` / `watch_next_payment` | 前/後 N 天（unique，設定變更時重排）。`watch_next_payment` 同 `next_payment` 的取消排程與寄送狀態複查（commit 4d3763c） |
| `watch_end` | **已停用**（v3.3.7 起 `end` 改由狀態轉換觸發，UI 從未提供此選項） |
| `customer_cancelled` | 終端客戶於「我的帳號」**自行**取消訂閱時觸發（issue #20）。收件人是**經銷商**（站台 `admin_email`，不 Bcc），非終端客戶；立即寄出（UI 鎖 days=0/after）、不 unique（每次取消都寄）、寄送當下不複查狀態（取消是歷史事實）。管理員後台取消與金流扣款失敗**不**觸發。觸發 hook 是 WCS `woocommerce_customer_changed_subscription_to_cancelled`——hook 名取自「客戶請求的狀態」（取消一律請求 cancelled），非落地狀態；落地 pending-cancel 或 cancelled 皆 fire 同一 hook，`_to_pending-cancel` 永不觸發（不綁）。客戶照舊另收 `end` 信（若有啟用），互不影響 |

**issue #22 補排**：`next_payment` / `trial_end` 兩種信的唯一排程入口是 `woocommerce_subscription_date_updated`，而新訂閱 fire 該事件時 `pp_linked_site_ids` 尚未寫入 → `schedule_email()` 的 `is_site_sync()` 守門直接 return → **新訂閱的第一個週期排不進去**（下次續訂成功時 WCS 會重算 `next_payment` 而自然補排，所以不是「永遠」）。修法是監聽 `pp_linked_site_ids_updated` 補排一次（`SubscriptionEmailHooks::backfill_subscription_emails()`，白名單 `BACKFILL_ACTIONS`）。⛔ **白名單絕不可加入 `site_sync`**——該 hook 在 PowerCloud 路徑是開站流程內同步 fire，加了會原地重現 issue #21 並擴散到 WPCD。⚠️ **也不含 `watch_next_payment` / `watch_trial_end`**：Powerhouse 的 `Times` DTO 沒有這兩個屬性，`SubscriptionEmail::get_timestamp()` 的 `isset($times->{$action_name})` 必為 false，一律落到 `time() + shift`——operator=before/days=0 時被 `$skip_if_past` 丟掉（補了也是空轉），operator=after 時則排出「從補排當下起算 N 天」的錯誤錨點。它們只出現在解綁時的清除白名單 `UNBIND_UNSCHEDULE_ACTIONS`（清除查的是 pending action，不經過 `get_timestamp()`，對 watch_* 完全有效）。補排時若「寄送時點已過」一律跳過（`schedule_email()` 的 `$skip_if_past`），避免被 `max()` 夾成「現在」而立刻寄出「N 天後將扣款」。

注意：`subscription_failed` / `subscription_success` / `end` 三種信由 `woocommerce_subscription_status_updated`（`SubscriptionEmailHooks::on_status_updated()`）觸發，`customer_cancelled` 由 WCS customer hook（`SubscriptionEmailHooks::schedule_customer_cancelled_email()`）觸發，皆**不走** Powerhouse Action hook；其餘仍走 Powerhouse。WCS 每次排程續訂都會短暫 active → on-hold → active，催繳信與成功信因此固定有最少 10 分鐘排程緩衝 + 寄送當下狀態複查（催繳信須仍 on-hold、成功信須仍 active）；兩者亦互為反向取消，防止震盪期間同時寄出。`SUBSCRIPTION_SUCCESS` Powerhouse hook 仍用於 DisableHooks / LC，Email 不走此路徑。

### 支援的 ##TOKEN## 值

`##FIRST_NAME##` `##LAST_NAME##` `##NICE_NAME##` `##EMAIL##`
`##DOMAIN##` `##FRONTURL##` `##ADMINURL##`
`##SITEUSERNAME##` `##SITEPASSWORD##` `##IPV4##`
`##ORDER_ID##` `##ORDER_ITEMS##` `##ORDER_STATUS##` `##ORDER_DATE##`
`##URL##`（站台網址，來源 `pp_site_url`；開站信 payload 也已帶入）
`##CHECKOUT_PAYMENT_URL##` `##VIEW_ORDER_URL##`

---

## 常見陷阱

1. **Multi-value meta** — `pp_linked_site_ids` 每個訂閱有多行。永遠使用 `ShopSubscription::get_linked_site_ids()`，不要用 `get_post_meta($id, 'pp_linked_site_ids', true)`。

2. **PowerCloud 需要 API key** — 如果 transient 不存在，`FetchPowerCloud::site_sync()` 會拋出異常。管理員必須先在**新架構權限** tab 認證。

3. **模板選項快取 7 天** — 在商品編輯器使用「清除快取」按鈕或呼叫 `POST /clear-template-sites-cache`。

4. **Email 順序** — `Token::replace()` 在 `wpautop()` 之前執行，不可反轉順序。

5. **`pp_create_site_responses` 的結構是 list，寫入用合併、讀取要「成功優先」** — 實際存的是 `[{status,message,data}]`。issue #23 之前 `Order.php` 讀 `[0]['data']`、`Token.php` 讀 `['data']`（少一層），後者必然取不到值。現已收斂到 `SiteSync::get_create_site_responses()` / `get_first_site_response_data()` / `extract_site_url()`，**不要再各自 `json_decode`**。寫入端是 `array_merge(既有, 本次)` 而非覆寫（多商品部分重試時才不會擠掉第一個站的紀錄），**因此讀取端必須挑「第一筆 2xx」**——否則「開站失敗 → 合法重試成功」的訂單，第 0 筆永遠是那次失敗的，後台欄位、metabox 與 `##URL##` fallback 會一直顯示錯誤資訊。全部失敗時才退回第 0 筆（錯誤內容本身是追查線索）。注意 `data` 型別在兩架構不同：PowerCloud 是 assoc array、WPCD 是 stdClass。

6. **僅首次付款觸發開站** — `SiteSync::site_sync_by_subscription()` 檢查 `count($order_ids) === 1`（僅父訂單）。續訂**不會**觸發新建站。

7. **v2→v3 相容代碼** — `Bootstrap::compatibility_settings()` 標記 `@deprecated v4`，下個大版本刪除。

8. **ActionScheduler 註冊順序** — Scheduler `::register()` 必須在任何可能觸發排程的 action 之前呼叫（Bootstrap 中已正確設定，不要重排）。

9. **PowerCloud 開站回應 201** — 成功回應碼是 HTTP 201（非 200），`SiteSync::site_sync_powercloud()` 依此判斷是否發送 Email。

10. **延遲寄信 4 分鐘** — PowerCloud 開站後透過 `as_schedule_single_action(time() + 240, ...)` 延遲 4 分鐘發送帳密 Email，暫存資料在 `email_payloads_tmp` meta。

11. **Connect.php 底部有 `new Connect()`** — 這是舊代碼，Connect 類別同時使用 SingletonTrait 和底部 `new Connect()` 初始化。

12. **PowerCloud 停用/啟用回傳 bool** — `FetchPowerCloud::disable_site()` / `enable_site()` 只有 HTTP 2xx 才回傳 `true`（issue #13）。呼叫端必須依回傳值決定訂單備註與 log 等級，不可無條件記成功。另外 PowerCloud API key 禁止 raw 落地 log，一律經 `mask_api_key()` 遮罩（len + sha256 前綴）。

13. **停用/啟用架構只看網站編號，不看商品** — 一律**逐站**用 `LinkedSites::get_host_type($site_id)`：純數字 → WPCD，UUID → PowerCloud，其他格式回 `null`，不送出並寫訂單備註。商品的 `power_partner_host_type` 只決定新站開哪。同一筆訂閱可以同時綁兩種架構的站，拿商品設定判斷會把請求送錯主機、停用靜默失敗、卡照扣（issue #18、#62）。`resolve_host_type()` 保留給既有呼叫端，新程式不要用。`Fetch` / `FetchPowerCloud` 的 `disable_site()` / `enable_site()` 回傳 bool，`partner_id` 為空時直接回 `false` 不送出。

14. **WPCD site id 是數字、PowerCloud websiteId 是 UUID** — 此不變量由站長確認，常見陷阱 13 靠它判斷架構。若未來 PowerCloud 改發其他格式的 websiteId，要先改 `get_host_type()`，否則停用與啟用都不會送出（只留備註）。


15. **計費推送異常一律只寫 log，不寄信給任何人** — `DailyBillingCron` 的所有中止／失敗路徑走 `log_alert()`（原 `notify_admin()`，已移除 `wp_mail`）。**經銷商與服務商信箱兩者都不寄**：寄給經銷商（站台 `admin_email`）沒用，每一種原因的處置——進後台改設定、找開發者、聯絡接收端管理員——都不是收一封信能解決的，排程又由 `Bootstrap.php` 無條件註冊、不問有沒有連結過帳號，模板站與 clone 站全都照跑照寄，噪音會把真正該被看見的告警淹掉；改寄服務商信箱（`info@morepower.club`，v3.5.1 加入後隨即移除）同樣沒用，換收件人沒換掉問題，處置一樣是回站上翻 log、對兩端契約。**新增任何告警路徑一律呼叫 `log_alert()`，不得再引入 `wp_mail`；要加回寄信前先回答「收信人拿到信之後，會做什麼是光看 log 做不到的」。** 代價：異常只能靠 log 或接收端的 stale 資料發現。


16. **告警 log 的 context 由 `alert_context()` 統一組出** — 內容為站台網址／partner_id／已綁定 dealer_id／業務日／原因代碼；`partner_id` 與 `dealer_id` 是與接收端對帳時要報的兩個號碼，`site_url` 讓 log 被集中收集時仍分得出是哪一台（blogname 不能用——沒改過站名的站全叫「我的網站」）。金額（`total_amount`）與站數（`site_count`）只在**算得出來**時才帶——前置中止（`no_api_key`）發生在抓網站清單之前，硬填 0 會讓讀 log 的人誤以為「今天本來就沒錢可收」。唯一不走 `log_alert()` 的是 `no_partner_id`：只留原地的 error log，因為「裝了外掛但從未連結」的站每天都會走到這裡，而這類站沒有任何錢會漏，不值得多一筆帶完整 context 的告警。

17. **開站有冪等鍵與併發鎖，動 `site_sync_by_subscription()` 前先讀懂順序** — `count($order_ids) !== 1` 只擋「續訂」，擋不住「付款完成事件重送」（重送時 related orders 仍是 1 筆）。現在有兩層：**併發鎖**（`pp_site_sync_lock_{order_id}`，裸 `INSERT IGNORE` + `try/finally`，timeout 900 秒 > API 的 600 秒）擋同一瞬間的併發；**item 層級冪等旗標**（`_pp_site_sync_completed_at`）擋事後重送。**鎖必須在三道既有守衛之後才取**——否則每次續訂事件都白搶一次鎖，且會在同一個 PHP process 留下殘鎖連鎖擋掉後續開站。`add_option()` **不能當鎖**（它是 `INSERT ... ON DUPLICATE KEY UPDATE`，重複不會失敗），`wp_cache_add()` 也不行（預設物件快取不跨 request）。 **鎖值格式是 `{timestamp}:{隨機}`**：前半判逾時，後半是持有者身分。釋放必須是條件式 `DELETE ... WHERE option_value = 我寫進去的值`，不可用 `delete_option()`——逾時接管後，原持有者（還活著、只是跑很久）的 `finally` 會把接管者的鎖刪掉，保護窗口提前消失。身分只用時間戳也不夠：秒級精度下接管者與被接管者的值可能完全相同。


18. **`email_payloads_tmp` 是 FIFO 佇列，不是單筆** — 一張訂單多商品各開一站時，兩個 `powerhouse_delay_send_email` 排程的 args 完全相同（同一個 `to` + `subscription_id`），無法區分。改成佇列前，第二站會覆蓋第一站 → 先跑的排程寄出第二站帳密並刪 meta → 第一站帳密永久遺失。`normalize_payload_queue()` 的 `array_is_list()` 分支負責相容舊格式（升級當下已排程但未執行的 action），**不可移除**。 **寄送失敗時不可原地保留不消費**：排程數量與 payload 數量是一對一的，原地不動等於燒掉一個排程而佇列沒前進，頭部持續失敗會把後面的站一起卡死（head-of-line blocking）。現在的作法是「失敗 → 計數 +1、payload 移到隊尾、排一次 `EMAIL_RETRY_DELAY` 後的重試」，連續 `EMAIL_PAYLOAD_MAX_ATTEMPTS` 次才丟棄並記 critical + 寫訂單備註（那是明文 `wp_admin_password` 唯一的存放處，丟棄前必須讓經銷商知道要手動補寄）。內部欄位 `_pp_send_attempts` 與 `_pp_sent_email_keys` 在寄信前會從 tokens 剝掉。

    ⚠️ **重試是「整份 payload」重排，所以必須跳過上一輪已寄達的模板**：站台可以設多個 `site_sync` 模板，A 寄達、B 失敗時若不跳過，客戶會收到最多 `EMAIL_PAYLOAD_MAX_ATTEMPTS` 封內容相同的帳密信。已寄達清單記在 `_pp_sent_email_keys`，經 `send_mail()` 的 `$options['skip_keys']` 傳回去。**記 email `key` 不是 `action_name`**——所有開站模板的 action_name 都是 `'site_sync'`，分不出是哪一封。

    ⚠️ **`send_mail()` 的例外必須接住**：payload 已被 `array_shift` 取出，但佇列新狀態要等函式尾端的 `save()` 才落地。例外若往上拋，meta 不改寫、不排重試，而排程已被消耗——雙站訂單會剩下一份「沒有排程會再去讀」的 payload。接住後走與 `wp_mail` 回 false 相同的計數/重排路徑。

    ⚠️ **不可因為「防呆中止是確定性失敗」就提前丟棄 payload**：它仍是 `wp_admin_password` 唯一的存放處，提前丟等於連手動補寄的原始資料都沒有。噪音（重複告警）由 `$options['notify_dealer_on_abort']` 去重解決（只在 `$attempts === 0` 時為 true），代價遠低於資料遺失。


19. **開站回應的 `data` 型別在兩架構不同** — PowerCloud 是 assoc array、WPCD 是 **stdClass**（`Fetch::site_sync()` 的 `json_decode` 沒帶 assoc）。寫入 meta 前一律經 `normalize_response_data()` 正規化，否則讀取端的 `is_array()` 對 stdClass 判 false（WPCD 訂單備註會變成空字串）。另外成功判定要用 **2xx 區間**，不是 `=== 200`——PowerCloud 成功回 201。


20. **開站回應的 `data` 是對端 API 原文，顯示層一律遮罩** — PowerCloud 的建站請求帶 `wordpress.autoInstall.adminPassword`，回應可能原樣 echo 回來。訂單備註是經銷商可見、且會出現在 WooCommerce 訂單備註 REST API 的欄位，訂單列表欄位與 metabox 同樣是顯示層。三處都必須經 `SiteSync::mask_sensitive()`（依 `SENSITIVE_KEY_PATTERNS` 的 key 關鍵字遞迴遮罩）。用關鍵字而不是允許清單——對端欄位會演進，允許清單漏一個就是洩漏，關鍵字漏一個只是多顯示一個非敏感欄位。⚠️ **只遮顯示，不遮儲存**：存進 meta 的 `data` 必須保留原文，`DisableHooks` / `DisableSiteScheduler` 的相容 fallback 要從裡面讀 `websiteId`。


21. **`is_same_site_ids()` 必須用字串比較，不可 `(int)` 正規化** — PowerCloud 的 websiteId 是 UUID，`(int)` 之後全部變成 `0`：UUID-A → UUID-B 的換綁會被判成「無變更」，`update_linked_site_ids()` 直接 `return false`，meta 不寫入（綁定靜默遺失）、`pp_linked_site_ids_updated` 也不 fire（補排與第三方監聽者全部收不到）。排序要指定 `SORT_STRING`——預設的 `SORT_REGULAR` 會把純數字字串當數值比，UUID 與數字 id 混在同一筆訂閱時排序不穩定，會讓相同集合被判成不同。數字 id 的既有行為不受影響（`'101'` 與 `101` 經 strval 後同樣是 `'101'`）。


22. **開站通知信被防呆全數擋下時要主動告警經銷商** — `send_mail()` 的 `REQUIRED_SITE_TOKENS` 防呆是對的（寧可不寄，也不要把 `##SITEPASSWORD##` 寄給終端客戶），但它把失敗模式從「客戶收到有佔位符的信」變成「客戶一封都收不到」，而 `/customer-notification` 仍回 200、CloudServer 不會重送——沒有任何人會知道。因此「有模板被擋下且一封都沒寄成功」時，直接以 `wp_mail` 寄告警到站台 `admin_email`（**不是** `DailyBillingCron` 的 `ALERT_MAIL_TO`：改模板、查回調、手動補寄都是經銷商這一側的事）。只在全滅時發，避免多模板情境的雜訊；不可再走一次 `send_mail()`，會遞迴。**重試路徑要把它關掉**（`$options['notify_dealer_on_abort'] = false`）——tokens 每輪都一樣，防呆必然再次全擋，不去重會寄出 `EMAIL_PAYLOAD_MAX_ATTEMPTS` 封相同告警把真正要看的那封淹掉。

    ⚠️ **與第 15 條「不得再引入 `wp_mail`」的關係**：第 15 條的檢驗是「收信人拿到信之後，會做什麼是光看 log 做不到的」。這一條**通過**該檢驗，所以是刻意保留的例外——經銷商收到信後的動作明確、唯一且有時效性：**立刻手動補寄帳密給正在等的客戶**（明文 `wp_admin_password` 只存在於訂單備註），而經銷商沒有理由、也不會每天去翻 log。計費告警通不過，是因為它的處置（回站上翻 log、對兩端契約）本來就從 log 開始，換個收件匣並沒有換掉問題。⛔ 之後**新增任何告警路徑前，一律先回答同一個問題**；答不出來就只寫 `log_alert()`。


23. **開站 2xx 不等於綁定成功——綁定多一個 `websiteId` 條件** — `site_sync_powercloud()` 只在 `$response_obj->data['websiteId']` 非空時才寫 `pp_linked_site_ids`，但 `pp_site_url`、開站通知信排程、以及呼叫端的冪等旗標全都只看 HTTP 2xx。`FetchPowerCloud::site_sync()` 的 `data` 是 `json_decode($body, true)`，空 body / 非 JSON / 對端改欄位名都會讓它變成 `null`；而成功判定已從 `=== 201` 放寬為 2xx（200 / 202 也會進來）。缺 id 時 `is_site_sync()` 為 false → 停用/恢復、所有生命週期信、issue #22 補排全部**靜默**失效。**旗標仍然照落是刻意的**：放行重試會讓 PowerCloud 再建一個站（計費、資源、客戶收到第二組帳密都不可逆），而缺的只是一個 id——經銷商可從 PowerCloud 後台以 `namespace` 查出 websiteId 手動補綁。代價不對稱，所以選「可修復但需人工」。⛔ 但**絕不可靜默通過**：該分支必須寫 critical log + 訂單/訂閱備註（含 namespace），否則沒有任何人會知道。


24. **`update_linked_site_ids()` 收到的是「完整清單」，四個寫入點一律附加語義** — 傳 `[$new_site_id]` 等於宣告「這個訂閱只有這一個站」。`/customer-notification` 原本就是這樣傳，一張訂單兩個商品各開一站時，第二次回調會擠掉站 1：站 1 從此不會被停用/恢復（錢照扣），而 `pp_site_url` 是「第一個站先寫、之後不覆蓋」，於是 `##URL##` 指向站 1、綁定卻只剩站 2；更糟的是 `pp_linked_site_ids_updated` 會 fire，把這次靜默遺失當成一次正常變更通知出去。四個寫入點（PowerCloud 開站、`/customer-notification`、`/link-site`、後台手動編輯）除了後台手動編輯（本來就是全量覆寫的 UI）之外，一律「先 `get_linked_site_ids()` 再 `in_array` 去重附加」。 REST `change-subscription` 的 `linked_site_ids` 同樣是完整清單（「變更客戶」視窗列出全部網站供增減）；只知道自己這一站的呼叫端（網站列表的「綁定訂閱」）要帶 `mode: 'append'`，走 `ShopSubscription::append_linked_site_id()`（issue #60）。

25. **⛔ 不可再把任何 CloudServer 憑證 localize 到前端，或放進 REST 回應** — 共用帳號就是經 `Bootstrap` 的 `wp_localize_script`（`t` = base64(帳號:密碼)）輸出到每個前台頁面，連匿名訪客都拿得到；另外公開的 `GET /account-info` 回傳經銷商真實帳密，加密用的是公開 passphrase（`Plugin::$kebab`）的 CryptoJS 密文，任何人都解得開。現在 `Bootstrap` 不再輸出 `t` / `cloudBaseUrl`（`Bootstrap::$t` 屬性與 `Base::set_api_auth` 的賦值仍在，只是沒人輸出），`/connection` 回應只有身分與連線模式。新增任何 localize 欄位或 REST 回應前，先確認沒有夾帶 `CredentialStore` 的內容；`CredentialExposureHotfixTest` 守的就是這件事。

26. **呼叫 CloudServer 一律經 `CloudClient`，不可直接拿 `Fetch::cloud_headers()` 去打 `wp_remote_*`** — 那組 headers 的 `Authorization` 永遠是共用帳號（legacy），繞過 `CloudClient` 等於同時繞過 dealer 模式與「專屬密碼被拒 → 當次改用 legacy 重送」，共用帳號被 CloudServer 撤銷時該呼叫點就是第一個斷的。`Fetch`、`BillingPushClient`、`LinkedLC`、LC 4 檔（`LifeCycle` / `Api` / `Deprecated` / `ExpireHandler`）都已改走它；LC 原本用 Powerhouse 的 `Api\Base`，`CloudClient` 的 `remote_get/post/delete` 簽名刻意與它相同，所以是以 `use ...CloudClient as CloudApi` 別名換入、呼叫端不用改。`cloud_headers()` 是 `CloudClient` 組 request 的底：`Content-Type`、`X-PP-Client-Version` / `X-PP-Site` telemetry（供 CloudServer 統計還有哪些站用舊版、舊憑證，不參與驗證），`Authorization` 則由 `CloudClient` 依模式覆寫。

27. **`CloudClient::CREDENTIAL_REJECTED_CODES` 只能放「憑證本身被拒」的錯誤碼** — 現有 `incorrect_password`、`invalid_username`、`invalid_email`、`application_passwords_disabled(_for_user)`、`rest_forbidden`、`rest_not_logged_in`、`auth_required`，且只在 HTTP 401/403 時才認。加入 `partner_mismatch` / `not_owner` 這類「身分正確但無權操作」的碼，等於 CloudServer 正確擋下越權後，client 換成權限更大的共用帳號重送一次，**繞過 CloudServer 的歸屬檢查**。錯誤碼先看 `data.error_code`（CloudServer 契約），沒有才退回 WP REST 的 `code`。`BillingPushClient::PERMANENT_ERROR_CODES` 方向相反：放 `partner_mismatch`、`legacy_auth_disabled`（重試也不會好，要立即通知）。

    ⚠️ **唯一的窄例外：`LEGACY_ON_NOT_OWNER_ENDPOINTS`（`license-codes/recover`、`license-codes/expire`）**——呼叫端以 `$args['legacy_on_not_owner'] = true` 明確開啟、且 dealer 模式收到 403 `not_owner` 時，以 legacy 重送一次（**不**標記專屬密碼失效，那不是憑證問題），並寫 warning log（ids、partner_id）。只有 `LifeCycle::subscription_success()` 與 `ExpireHandler::action_callback()` 開啟。它不構成越權，理由三個：(1) ids 來自本站訂閱的 `lc_id` meta，不是瀏覽器輸入，`ProxyApi` 與其他呼叫點一律不開；(2) 這兩個操作 legacy 本來就允許——存量授權碼的 post_author 可能不是本經銷商（例如在 CloudServer 後台建立後才綁到訂閱），CloudServer 的 DEALER 歸屬檢查會擋，不重送等於客戶補繳後授權恢復不了；(3) legacy 關閉後這條路自然失效（重送回 401 `legacy_auth_disabled`），所以**關閉 legacy 前必須依 warning log 修正這批授權碼的 post_author**。⛔ 不可把其他端點加進白名單，也不可拿掉 opt-in 旗標。

    授權碼 API 的成敗一律用 `CloudClient::is_success()`（HTTP 2xx）判定，失敗說明用 `CloudClient::failure_message()`（HTTP status + 錯誤代碼 + 上游 message），**不可只看 `is_wp_error()`**——CloudServer 的業務錯誤（403 `not_owner`、401 `legacy_auth_disabled`、5xx）回來時不是 `WP_Error`，舊寫法會在訂單備註記「✅成功」而沒有人發現。LC 的失敗統一走 `LifeCycle::log_failure()`（備註「❌失敗」+ error log）；`create_lcs` 失敗時不寫 `lc_id`；`Core\Api` 的更新/刪除把上游非 2xx 的 status 原樣回給 AdminApp。

28. **`v3/connect` 必須用 `MODE_NONE`（不帶 Authorization）** — 公開端點也不能順手帶共用帳號：共用密碼一旦被 CloudServer 撤銷，WP core 會在 permission callback 之前就把整個帶著已撤銷 `Authorization` 的請求回 401，連公開端點都打不進去，經銷商就再也換不到專屬密碼。

29. **「查身分」類請求不可走自動 fallback** — `v3/identity`、legacy `POST identity`、`logs/{id}/detail` 一律用 `request_with_mode()` 指定模式。`request()` 的 dealer → legacy 重送會查到**共用帳號自己的身分**，不是這位經銷商的。`logs/{id}/detail` 另外要處理帳密：`ProxyApi::forward_log_detail()` 先試 dealer（不帶帳密），憑證被拒才 `mark_dealer_invalid()` 並以 legacy 重送、由 PHP 補上 `CredentialStore::get_legacy_account()` 的 email/password；瀏覽器送來的 `email` / `password` 一律先剝掉。

30. **前端「重新登入」不可先 `DELETE /connection`** — 重新登入只切換 `isReconnectingAtom` 顯示 Login，`POST /connection` 成功時才直接覆寫、失敗不動既存憑證。先 DELETE 的話，使用者在登入畫面放棄或打錯密碼，整站就斷線（開站、停用/恢復、授權碼全部失效）。同理 `useDisconnect` 失敗時不可切回登入畫面——PHP 端連線仍在，重新整理後會自動登入。

31. **Proxy 的身分與歸屬由 PHP 決定，不信任瀏覽器** — `ProxyApi::ROUTES` 第 4 欄的身分參數一律以本站 `power_partner_partner_id` 覆寫；非管理員另外強制 `customer_id`；`change-domain` / `toggle-ssl` 轉送前先 `GET apps?user_id=<partner>&customer_id=<自己>` 確認 `id` 屬於該客戶（CloudServer 舊版沒有歸屬檢查），確認不了（非 200）回 502 而不是放行。新增 proxy 路由要在 `ROUTES` 逐條宣告（不用 catch-all regex），並決定 audience、是否加入 `CUSTOMER_SCOPED_ROUTES` / `CUSTOMER_OWNERSHIP_ROUTES`（map：路徑 => 要確認的對象，`OWNERSHIP_APP` 或 `OWNERSHIP_LICENSE_CODES`）。`license-codes/release` 也要確認歸屬：CloudServer 在 legacy 模式只比對 `customer_id`，不同經銷商站上編號相同的客戶可以互相釋出對方的授權碼。`logs/{log_id}/detail` 的 regex 刻意用 `[\w\-]*`（與 CloudServer 相同），非法值要由 CloudServer 回 400，不是在這裡變 404。

32. **`GET /customers`：`get_users(['include' => []])` 會回傳「全部」使用者** — 3.5.5 起此端點需登入，非管理員只能查自己（`user_ids` 不含自己 → 空陣列）。`$user_ids` 為空時必須在呼叫 `get_users()` 之前就回空，不可讓空陣列流進去，否則「過濾到空」會退化成「撈出全站會員的 email」。

33. **模板列表失敗要寫負面快取，且前台不呼叫它** — `Fetch::get_allowed_template_options()` 抓取失敗（`WP_Error` 或回應沒有 `data.list`）時寫空陣列 5 分鐘（`ALLOWED_TEMPLATE_OPTIONS_FAILURE_TTL`），否則 CloudServer 撤銷共用帳號、或經銷商尚未重新連線時，每次載入 AdminApp / 商品編輯頁都再打一次（timeout 120 秒）。尚未連線（沒有 `partner_id`）時根本沒發請求，不寫快取。`Bootstrap` 只在 `is_admin()` 才呼叫它——前台每個 page view 都會跑到 localize，快取為空時會變成「每個訪客 × 每一頁」打一次 CloudServer。

34. **`Utils\Base::set_api_auth` 的寫死憑證只剩 legacy fallback 用途** — 要等 CloudServer 關閉 legacy（H1）之後才能移除；屆時 `CloudClient::authorization()` 的 legacy 分支、`Fetch::cloud_headers()` 的 `Authorization`、`Bootstrap::$t` 一併清掉。在那之前不可刪（會讓尚未換到專屬密碼的經銷商斷線），也不可新增依賴它的呼叫點（新程式碼一律走 `CloudClient`）。

35. **Cloud 連線的任何異常都不寄信** — 遷移失敗、專屬密碼被拒、帳密錯誤只寫 `Plugin::logger` 或顯示 wp-admin notice（`Notices`）。判斷與文案只有一處：`ConnectionService::attention()`，AdminApp 的 `MigrationAlert` 也讀它回傳的 `connection.message`，前端不可寫死文案。**「目前功能不受影響」只在最近 24 小時內真的看過共用帳號請求成功時才說**（`legacy_ok_at`）——根除後專屬密碼被撤銷時，`status()` 不會去試共用帳號，不能靠「沒看過它失敗」推論它還能用。CloudServer 停用或根除共用帳號、而本站也沒有可用的專屬密碼時，文案是「雲端連線已中斷，請重新登入」（全域顯示，試關結束、共用帳號恢復成功時立即消失）；不符資格是「此帳號目前不符合經銷商資格，共用帳號停用後將無法使用雲端功能，請聯繫站長路可」（兩個階段都正確）；有 partner_id 卻讀不到任何憑證（salts 重產、host 改變、帳密只存在瀏覽器的很早期站）時提示「共用帳號即將停用，請重新登入一次」——這一則**只在 Power Partner 頁面與 wp-admin 首頁顯示**（`SCOPE_POWER_PARTNER`，`Notices::in_scope()`），模板站或 clone 站帶著 partner_id 時，終端客戶看不懂。與第 15 條同一原則，不得新增 `wp_mail`；通知經銷商更新由營運方自行處理。

36. **wp-env 測試要帶 `WP_ENV_CORE="WordPress/WordPress#7.1"` 與 `WP_ENV_TESTS_PORT=8898`** — 最新版 WooCommerce 需要 WP >= 7.0，`.wp-env.json` 釘的 6.9 會因外掛啟用失敗而讓 wp-env rollback（看起來和 port 撞號一樣是「容器起完就被 destroy」，先看 `wp-env start` 的 log 尾巴）。power-partner 測試 port 用 8898，預設的 8896 會與 power-partner-server 撞號。**每次 `wp-env run` 都要帶同一組環境變數**；全 suite 一次跑會 OOM，分檔跑。

37. **`DailyBillingPushTest::test_payload_carries_partner_id_and_billing_date` 在每天 UTC 16:00–21:00 必定失敗，是既有問題，與 Cloud 改動無關** — payload 的 `billing_date` 取自「最近一次 21:00 UTC 排程時刻」（刻意設計，見 `DailyBillingCron`），測試卻拿 `get_billing_date()`（現在 + 8 小時）去比；UTC 16:00 之後 UTC+8 已跨日，但最近一個排程時刻仍是前一天，兩者差一天。判斷回歸時先排除這個時段，不要為了讓它變綠去改 `DailyBillingCron`。

38. **⛔ 經銷商真實密碼的失敗次數會累積在本站主機的 IP 上，同主機所有經銷商站一起被封鎖** — CloudServer 驗證真實密碼（`v3/connect`、`POST identity`、點數明細）走 `wp_authenticate()`；cloud.luke.cafe 裝了 Fluent Security，依**來源 IP** 計數（30 分鐘 5 次）後封鎖整個 IP，封鎖期間每次嘗試都會延長，而且設定成「不記錄」時仍會計數（它把字串 `"no"` 當真值）。3.6.0 之前這些請求來自經銷商自己的瀏覽器 IP；改由本站 PHP 送出後，來源變成**本站主機**——WPCD 上多個經銷商站共用出口 IP 時，一位經銷商改了雲端密碼、每次打開 AdminApp 重送一次舊密碼，就能讓同主機所有站的開站、停用、計費全部 401。所以：(1) 所有送出真實密碼的路徑都經過**同一個閘門** `ConnectionService::send_with_real_password()`（`power_partner_cloud_real_password_gate`）：滑動 30 分鐘內帳密失敗 2 次就擋；**收到任何 429 冷卻 30 分鐘、完全不送**（Fluent 封鎖期間每次嘗試都會延長封鎖）；每「送出一次」各自計數。(2) CloudServer **明確**回「帳密錯誤」才寫 `power_partner_cloud_legacy_account_rejected`（24 小時後過期、允許再試一次），之後 `status()`、點數明細、`Migration` 都不再送出。(3) CloudServer（#23 起）的契約：`wp_authenticate` 失敗但**不是**帳密錯誤時，Fluent 封鎖 IP（`login_error`）與限流回 CredentialThrottle 的 429；驗證碼、2FA 等需要互動式驗證的情況回 403 `login_challenge`（見常見陷阱 39）；帳密錯誤的回應不變。client 把任何 429（HTTP 或 body 的 status）當暫時性錯誤：不標記帳密、遷移明天再試、啟動冷卻。舊版 CloudServer 分不出兩者，靠 24 小時過期與閘門把影響壓在每站每天 1 次。**應用程式密碼（dealer / 共用帳號）不受此限**：應用程式密碼錯誤時，core 在 permission callback 之前就回 401（`wp_validate_application_password` 不經過 `authenticate` filter、不觸發 `wp_login_failed`），走不到 CloudServer 的 `wp_authenticate()`，不會被 Fluent 計數，所以 `CloudClient` 重試 dealer 是安全的。判斷「帳密錯誤」只認 CloudServer 的固定回應（`ConnectionService::BAD_CREDENTIALS_MESSAGE`）；共用帳號被撤銷時 core 也回 401，但真實密碼沒被驗證，不可誤判。新增任何會送出真實密碼的路徑，一律套用這兩道限制（proxy 端點加進 `ProxyApi::REAL_PASSWORD_ROUTES`）。


39. **⛔ `login_challenge`（帳號需要驗證碼或兩步驟驗證）是永久性的，不可當成暫時性錯誤重試** — cloud.luke.cafe 上的登入驗證碼（Powerhouse captcha）、two-factor、Fluent 的 email 2FA 都會讓 `wp_authenticate()` 失敗，但不是帳密錯誤。CloudServer（#23 起）在 `POST identity`、`POST v3/connect`、`logs/{id}/detail` 遇到這類失敗時回 HTTP 403 + `data.error_code: 'login_challenge'`（Fluent 封鎖 IP、限流仍是 429，帳密錯誤的回應不變）。若當成暫時性錯誤：遷移永遠停在 pending、每天重試、沒有任何提示，根除後重新登入也一樣失敗；captcha 失敗還會被 Fluent 計數，email 2FA 每天寄一封驗證信給經銷商。所以（`ConnectionService::is_login_challenge()`）：(1) 不計入真實密碼閘門的失敗、也不觸發 429 冷卻；(2) 寫入 `power_partner_cloud_legacy_account_rejected`，reason 為 `login_challenge`——**不適用 24 小時過期重試**，之後 `status()`、點數明細、`Migration` 都不再自動送出真實密碼；(3) 遷移標 `failed`（reason `login_challenge`）；(4) **只有經銷商手動登入成功才清除**（`save_legacy_account()` / `delete_legacy_account()`）；(5) 手動登入收到它時回傳 CloudServer 的 message，不退回舊流程 `POST identity`（一樣過不了）。提示「此帳號啟用了登入驗證碼或兩步驟驗證，無法自動換成專屬密碼，請聯繫站長路可協助」（Power Partner 頁面與 wp-admin 首頁；共用帳號停用後改成全域）。⛔ 它不是「專屬密碼被拒」，不可加進 `CloudClient::CREDENTIAL_REJECTED_CODES`。另外，遷移**連續 3 天**（`MIGRATION_STUCK_AFTER`）停在 pending（不論原因，例如每天都 429）時提示「已連續 3 天無法自動換成專屬密碼，請到 Power Partner 重新登入一次；若仍失敗請聯繫站長路可」——起點記在 `power_partner_cloud_migration` 的 `since`，每日重試失敗不重設，手動重新登入才重新起算。

40. **⛔ PowerCloud API key 只能給 wp-admin 的管理員，不可再送到前台** — `Bootstrap::enqueue_script()` 只在 `is_admin() && manage_options` 時輸出 `powercloud_api_key`；前台（含管理員逛前台）一律是空字串，只輸出 `powercloud_connected`（已登入且本站有 key）決定要不要顯示新架構分頁。key 的範圍是整個經銷商帳號，API 不認識本站客戶，所以前台 UserApp 一律打 `/power-partner/powercloud/sites`（`Domains\PowerCloud\Core\CustomerSiteApi`），由 PHP 持 key 呼叫 API。不可把 `powerCloudAxios` / `usePowerCloudAxiosWithApiKey` 用回 UserApp。**歸屬判斷**（`CustomerSites::owned_by()`）：綁在自己訂閱上，**或** `adminEmail` 與自己的 email 相同。兩條是「或」，不可改成「綁在別人訂閱上就不給看」：經銷商用自己的帳號代客戶下單時，訂閱屬於經銷商，`adminEmail` 卻是客戶的帳單 email（`SiteSync` 取 `get_billing_email()`），這樣改會讓客戶的站消失。**已知限制**：WordPress 不允許兩個帳號用同一個 email，但註冊與改 email 都不驗證信箱；`adminEmail` 沒有任何帳號在用時（例如原客戶後來改了 email），別人用它註冊就能取得該站。**回應**：只回 `CustomerSites::PUBLIC_FIELDS`（允許清單，對端新增欄位預設不外流）；寫入操作不轉送上游回應（可能帶憑證），失敗只取 `message`，log 也不寫回應原文。**清單抓取失敗（`fetch_websites()` 回 null）一律回 502**，不可當成「沒有站台」或放行寫入。**網域變更可能要數分鐘**：`patch_website()` 逾時 290 秒（比瀏覽器的 300 秒先結束），`pp_upstream_unavailable`、閘道逾時在前端顯示「目前查不到結果」而不是「失敗」，否則客戶會重送；只有 `not_owner` / `invalid_domain` / `pp_upstream_error` 才是確定失敗。**只修程式不會讓已外流的 key 失效**：要作廢 key 必須在 `api.wpsite.pro` 端處理，本站重新認證或「登出」只換本地 option 與 transient。
41. **⛔ 前端打 `/power-partner/cloud/*` 時，query string 不可帶數字的 `author`** — Wordfence 的「Prevent discovery of usernames through '/?author=N' scans」在 WordPress 解析網址的 `request` filter 就檢查 `$_GET['author']`，是數字就直接輸出佈景主題的 404 頁並 `exit`，連 `/wp-json/` 底下也擋（`wordfenceClass::preventAuthorNScans`）。3.6.0 以前瀏覽器直連 cloud.luke.cafe 不受經銷商站的 Wordfence 影響，改走本站 proxy 後，開了這個選項的站授權碼列表全部 404（3.6.3 修正）。身分參數本來就由 `ProxyApi::ROUTES` 第 4 欄以 partner_id 覆寫，前端一律不送；症狀是回 HTML 404 而不是 REST 的 JSON 錯誤。
42. **⛔ 前端呼叫 REST API 時，query 一律放進 axios 的 `params`，不可自己在網址後面接 `?key=value`** — 永久連結設為「純文字」的站，`rest_url()` 是 `/index.php?rest_route=/…`，本身已經有 `?`；再接一個 `?` 會讓後面整段變成路由的一部分，端點回 404（issue #58）。陣列也直接放 `params`（axios 會送成 `ids[]=1&ids[]=2`）。同一類站的 `rest_route` 會出現在本站收到的 query，`ProxyApi::FRAMEWORK_PARAMS` 負責不把它與其他 REST 框架參數轉送到 CloudServer（它們只屬於本站，送過去會回 403）。PHP 端送往 CloudServer 的 GET 參數統一由 `CloudClient::with_query()` 編碼：`ProxyApi::forward()` 由 PHP 決定的身分參數（partner 身分、`customer_id`）在 GET 固定排在前面；POST body 維持原本的欄位順序。呼叫端一律傳**未編碼**的原始值，不可先自行 `rawurlencode()`，也不要改回 `add_query_arg()`（它不編碼，含 `&`、`+`、`%` 的搜尋字會送錯）。新增轉送路由或改動網址組法時，`/wp-json/` 與 `?rest_route=` 兩種格式都要測。
43. **⛔ 訂閱／訂單的 meta 不可用 `get_post_meta()` / `WP_Query` 讀，授權碼一律經 `SubscriptionLicenseCodes`** — HPOS 開啟且關閉同步時，在 HPOS 下建立的訂閱在 postmeta 沒有任何 meta（posts 表只有 `shop_order_placehold`），從傳統搬過來的則停在搬移當下的舊值。舊版因此重啟不送請求、停用送出空清單。**停用授權碼的規則**：(1) 排程帶的是取消／到期當下綁定的授權碼，執行時只處理「排程帶著、而且現在仍綁定」的，⛔ 不可在執行時改讀目前的完整清單——舊版在 HPOS 關閉同步時排入的是空清單，那些排程更新後必須維持不停用任何東西。(2) 執行當下訂閱必須仍是 cancelled / expired（或取消後進了垃圾桶）。(3) 同一個授權碼綁在其他訂閱時，只有那些訂閱全部明確是 cancelled / expired 才停用，其他狀態、讀不到、查詢失敗一律保留（`Subscription\Utils\LiveBinding`）——舊版在 HPOS 關閉同步時換綁不會解除原訂閱，既有資料可能有重複綁定，程式不自動清理。(4) `LifeCycle::subscription_failed()` 忽略 `from_status` 已是失敗的事件：`Compatibility::reschedule_disable_site_scheduler()` 升級時會對早已取消的訂閱重新觸發 `SUBSCRIPTION_FAILED`。沒有停用的授權碼一律在訂單備註寫明原因。取消停用排程以訂閱 id 比對，不比對 `lc_ids`。
44. **⛔ 停用網站前必須確認它沒有綁在其他有效訂閱上，改綁一律經 `ShopSubscription::change_linked_site_ids()`** — `DisableSiteScheduler::action_callback()` 的兩條路徑（`pp_linked_site_ids` 逐站、沒有綁定時退回原始訂單 item 的 `websiteId`）都要先過 `SiteOwnership::get_keep_reason()`，規則與授權碼相同（`Subscription\Utils\LiveBinding`：只有明確 cancelled / expired 才算結束，查詢失敗一律保留）。改綁把原訂閱清空時會寫 `pp_linked_site_ids_cleared`：少了它，取消原訂閱會退回去停「原始開站紀錄」的網站，也就是已經改綁給別人、正在使用的站。更新前就已清空的訂閱沒有標記，仍走原本的退回路徑，由 `get_keep_reason()` 保護。以 meta 反查訂閱一律用 `Subscription\Utils\Base::find_ids_by_meta()`，`get_posts()` 在 HPOS 關閉同步時查不到任何訂閱（改綁因此不會解除原訂閱）。
45. **⛔ 同一張訂單可能有多筆訂閱，停用前一律問 `SiteOwnership`，執行當下一律複查狀態** — WCS 混合結帳會把一張父訂單拆成多筆訂閱，舊版把整張訂單的網站都綁在第一筆，所以「綁在這筆訂閱」不代表屬於它。規則：(1) `DisableSiteScheduler::action_callback()` 開頭以 `LiveBinding::is_ended()` 複查，不是 cancelled / expired（或丟棄前是這兩種狀態的垃圾桶，看 `_wp_trash_meta_status`）就不送。測試停用流程要用已結束的訂閱。(2) `SiteOwnership::get_keep_reason()`：綁在其他有效訂閱 → 保留；同一張父訂單（含訂閱切換）沒有其他有效訂閱 → 停用；若網站目前綁在這筆，而且另一筆曾明確解除過它（`pp_unlinked_site_ids`）、或開站紀錄能證明它不是這張訂單開的 → 停用；否則以「開站紀錄 → 訂單項目 → 結帳時唯一含有該商品的訂閱」判斷，屬於自己才停，屬於別筆或判斷不出來都保留並寫明原因。⛔ 不可只看訂閱目前的商品：切換方案後的新商品可能剛好是另一筆原本的商品，要從原始項目沿 WCS 的 `_switched_subscription_item_id` 找到現在的訂閱；後台直接換商品沒有紀錄，只要各訂閱的商品或週期和父訂單對不上（`is_edited()`）就一律視為無法判斷。項目的開站紀錄一律用 `get_recorded_site_id()` 讀最後一筆，舊版會累積成 `[X, Y]`。授權碼同理（`get_license_keep_reason()`），但本站只存授權碼 id，只要父訂單中有任何附授權碼的商品不確定屬於自己就保留。網站綁在同單另一筆已結束的訂閱、而那筆不會再處理時，後取消的這筆以 `note_sibling_sites()` 寫備註，不自動停。(3) 新開的 PowerCloud 站綁到商品所屬的訂閱（`SiteSync::get_owner_subscription()`），無法確定時維持原綁法；⛔ 只決定綁在哪，不可影響要不要開站、開幾次。WPCD 回調只有訂單編號，一張訂單有兩筆訂閱都開 WPCD 站時分不出來，仍綁第一筆、停用時保留。(4) 恢復訂閱時，綁定已清空、或網站明確屬於別的訂閱，就不重啟；判斷不出來照常重啟。
46. **換網域送出成功不等於變更成功（issue #59）** — 主機端只是排進佇列，數分鐘後才有結果，前後台都由 `js/src/components/DomainChange` 依站台列表的狀態顯示在該站那一列，不可再於送出後顯示成功。判斷邏輯在 `domainChange.ts`（不依賴 React，`pnpm test:js` 測試）：只採用送出之後才取得的列表；送出前就存在的失敗紀錄（比對 `at`）不當成這一次的結果；主機端網域已更新才算成功；查詢失敗顯示「目前查不到結果」。後台直接讀主機端欄位，前台由 `CustomerSites::to_public()` 整理成 `domainChange`——主機端的失敗原文可能帶其他網站的名稱與 IP，給客戶前一律經 `public_failure_reason()` 換成固定文案。舊架構（WPCD）查不到結果，只顯示「已送出，請稍後確認」。
47. **新架構網站列表的查詢參數只能送主機端認得的（issue #61）** — 主機端收到不認得的參數會整個請求回 400，搜尋就是因為送了 `websiteKeyword`（主機端拼成 `webisteKeyword`）而失效，並在 `bc2d81e` 被註解掉。參數一律由 `SiteList/websiteQuery.ts` 組出，兩種拼法都支援（收到 400 換另一種並記住），新增條件前先確認主機端有這個欄位。舊架構（WPCD）的 `apps` 端點沒有關鍵字參數，不能搜尋。
48. **換網域前的 DNS 檢查只提醒、不擋住送出（issue #63）** — 主機端 `GET /dns/check` 回目前的 A 紀錄與應指向的 IP；後台直接呼叫，前台走 `/powercloud/sites/{id}/domain-check`（先計次、再確認歸屬），⛔ 不可拿掉歸屬確認與次數限制，否則會變成任何客戶都能用的 DNS 查詢工具。判斷在 `DomainChange/domainCheck.ts`（不依賴 React，`pnpm test:js` 測試）：已指對直接送出；其餘（未指對、沒有紀錄、CDN 代理、網域被其他網站使用、無法檢查）先在視窗顯示結果，按「仍要變更」照樣送出。主機端不會回報代理，由前端比對 Cloudflare 公布的 IP 範圍；走代理的網域主機端一定會擋下，所以文案要請客戶先關閉代理。主機端把查詢失敗也回成空陣列，「沒有紀錄」因此不能說成網域不存在。舊架構（WPCD）沒有檢查端點，只在視窗顯示應指向的 IP。
49. **網站列表的「訂閱已結束、網站還開著」只標示，是否結束與停用走同一個判斷（issue #62）** — `Domains\Site\Core\SiteStatusApi` 只讀本站資料，以 `LiveBinding::is_ended()` 加 `SiteOwnership::get_keep_reason()` 判斷：網站可能屬於同一張訂單的其他有效訂閱時不標，免得經銷商照著標示停錯。還有停用排程的算寬限期，只寫預計日期。網站是否還開著由前端以列表資料判斷（`SiteSubscription/siteSubscription.ts`，`pnpm test:js` 測試），查不到或狀態異常寫「無法確認」，不可當成已停用。篩選時主機端與雲端都不知道訂閱狀態，前端要抓完整份網站清單再比對，抓不完就報錯，不可只顯示部分結果；沒有已結束的訂閱時不抓。訂閱有效但網站停著、而且本站有「打開中／打開失敗」紀錄或查到停用時，標「訂閱有效，網站沒有打開」，同樣只提示。
50. **⛔ 停用與重新打開（issue #62）：不可停掉有效客戶的站，也不可打開不是本站停的站** — `Domains\Site\Services` 分四個類別：`SiteState`（進度與排程）、`SiteHost`（兩種架構統一的查詢／停用／啟用）、`SiteDisabler`（停用）、`SiteStarter`（重新打開）。**停用**：(1) 每一站每次送出都是「存進度並排好結果確認 → 清快取重讀訂閱、複查 `LiveBinding::is_ended()`、綁定與 `SiteOwnership::get_keep_reason()` → 送出 → 再重讀一次」，順序不可調換：存進度之後才恢復的訂閱，由恢復流程看到這次停用；之前恢復的，由送出前的複查看到。程序中斷時由已排好的排程接手，多站訂閱也先替每一站排好。(2) 停用成功過一次就結束，留著 `done` 直到訂閱恢復後再次結束；無法排除「其實停用成功過、後來又被打開」時一律停止重試、只留標示（`CONFIRM_WINDOW` 30 分鐘、主機端錯誤與上次不同、有其他操作進行中）。升級時對已取消的訂閱重新觸發 `SUBSCRIPTION_FAILED` 不算新的一輪。(3) 新架構回 2xx 只是排進佇列，要查狀態才算數。舊架構逾時、502／503／504／520–524、或 HTTP 200 但沒有 `status`，都是「不知道結果」，先查狀態再決定；雲端每個版本的正常回應都帶 `status`。**重新打開**：(4) 停用可能還在進行（舊架構的啟用會先回成功、之後才停下來，新架構回 409），所以先查狀態，確定停著才送，失敗依 `SiteStarter::RETRY_DELAYS` 有限次重試，每次先複查訂閱仍有效。(5) 只打開 `is_ours` 的站。經銷商手動停的、本來就停著的、點數不足或試用到期停的、分不清的，一律不打開，只留備註與列表提示。更新前停用的站沒有紀錄，由訂單備註判斷（`was_stopped_by_old_version()`），v3.3.9 以前寫的是「停用網站，」、之後是「已停用網站，」，兩種都要認，「停用網站失敗，」不算；所以⛔ 不可更改「已停用網站」「已排程停用網站」「已重新啟用網站」「網站已手動」這幾種備註的開頭。(6) 從本站手動啟用或停用（`v2/toggle-site`、前台啟動／停止、後台新架構先呼叫 `/site-disable-retry/cancel`）後以人的決定為準；啟用失敗時由 `/site-disable-retry/restore` 還原，但訂閱已結束而且沒收到明確回應時不還原（網站可能已打開）。`is_ours` 只有看到網站真的開著才能清掉，處理中或查不到狀態一律再等一次。網站打開後以 `SiteDisabler::forget_stop()` 一併清掉其他訂閱對同一站的紀錄，已結束的要留 `done`（直接刪除會被舊備註再認回來），正在 `verifying` 的不可動。直接在主機端或雲端後台操作時本站不知道。(7) 停用與恢復共用 `DisableSiteScheduler::get_sites()`，商品刪除、改類型、沒有父訂單都照綁定處理。(8) 同一站可能同時歸好幾筆已結束的訂閱管（綁在多筆、或混合結帳舊資料裡沒有綁定而退回開站紀錄的那筆），一律用 `SiteDisabler::find_related_ids()` 找，⛔ 不可只看 `find_bound()`。只由一筆送出與重試，其他的由 `wait_for_others()` 存成 `pending`（原因 `WAITING`）等結果；只看**進行中**的進度（`verifying`／`retrying`），⛔ 不可因為另一筆的 `done`／`failed` 就跳過，那可能是另一輪，會漏停。等著的醒來時重新判斷，正在停用的那筆恢復、改綁或刪除時才接得下去；那筆放棄時等著的一併放棄，不重來一輪。看到網站「本來就停著」時，不可把另一筆的 `is_ours` 蓋成 false，否則恢復時不會打開。(9) 更新外掛不會回頭停用以前漏停的站，但更新當下還在寬限期的舊排程，會照新規則執行。(10) 兩個程序在同一秒停用同一站時仍可能都送出（停用兩次沒有影響），所以結果不可互相蓋掉：`finish()` 讀取並改寫各筆紀錄時以 `SiteState::with_lock()` 保護（只有這裡用鎖），任一筆有 `is_ours` 就全部沿用；另一筆還在 `verifying` 時不可替它記成不是本站停的。鎖內不可呼叫主機端。改動這段要用真的兩個程序同時跑，單一程序的測試看不到讀寫之間的空隙。(11) 外掛停用或退版期間到期的 `disable_retry` 會遺失，由 `SiteRecovery` 補排：只補「進度未完成、沒有排程、仍綁定」的，不連主機端；有人在後台取消了排程，視為不要再處理，改成放棄並留備註。停用還沒做完、外掛停用期間訂閱就恢復的也在這裡補（原因 `RESTORED`，和等待打開的一起優先）：照原本的進度排，由 `release()` 交給 `SiteStarter` 決定，⛔ 不可直接送啟用。已經停用完成（`done`）才在外掛停用期間恢復的不自動打開，列表以 `progress.step` 的 `stopped` 說明並請人手動啟用。
