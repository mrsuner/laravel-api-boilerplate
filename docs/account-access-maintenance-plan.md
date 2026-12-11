# 帳號存取維護與恢復分階段實作計畫

- 狀態：Phase 0／Phase 1 已完成並通過本節所列範圍的驗收；Phase 2–4 尚未開始，整體計畫保持開放。
- 建立及修訂日期：2026-11-01。
- 審查基線：backend commit `849d2d7`；當期交付與驗收見第 12 節，其餘內容為後續契約，不代表已交付。
- 適用範圍：`laravel-api-boilerplate` 的 public auth 與 internal admin API。
- 交付順序：Phase 0 契約落定 → Phase 1 安全基礎 → Phase 2 email change／Phase 3 最小 admin 維護 → Phase 4 恢復碼。

提供安全 email 變更、預存恢復碼、完整登入撤銷與少量 admin 維護操作。採用專案自行負責人工帳號所有權判定。第 9 節記錄本次已採納決策；各階段列出實施方案與可觀察的驗收條件。

## 1. 範圍與協調邊界

### 1.1 整體計畫範圍

納入 active-account enforcement、登入撤銷版本、nullable password、直接敏感驗證、明確 social linking、安全 email 變更、最小 admin 維護與使用者主動啟用的恢復碼。

本次施作批次僅交付 Phase 0／Phase 1。人工協助恢復不屬於整體計畫；不預建其欄位、permissions、endpoints 或流程狀態。未來出現實際人工恢復需求時另案設計，不影響本計畫驗收。

不納入 KYC、證件上傳、客服工單、多人審批、帳號合併、SMS recovery、完整風控、MFA/passkey、Dashboard/User App UI、通用驗證／idempotency framework、跨 cache driver 的新安全流程，以及已分叉專案的自動升級系統。保留既有 social links，不宣稱完成 provider compromise 的全面處置。

### 1.2 Admin authentication

本次沿用現有 `/internal/admin/v1` 的 admin-scoped Sanctum Bearer token、admin access middleware 與網路限制，只增加所需的 feature permissions 和直接 current-password 驗證。

Bearer 邊界必須確認是真實、仍存在且明確含 admin ability 的 personal access token；不接受 public cookie 的 transient token，也不以 `*` 代替明確 admin scope。這是既有 transport 的邊界修正，不建立新的 session guard。

Workspace 的 `docs/REACT_ROUTER_ADMIN_SPA_COMPANION_PLAN.md` 另有 admin cookie/session guard 提案，本計畫不以其改版為前置，也不新增 `auth/confirm`、confirmation window 或另一套 admin session lifecycle。未來 transport 改版應沿用本次 domain services、操作權限與驗收規則；需要調整的 HTTP authentication 另行協調。

### 1.3 實作原則

- 延用既有 controllers、Form Requests、Resources、domain services、Laravel transactions、Laratrust 與 PHPUnit；不新增 workflow engine 或 repository layer。
- App/Web 共用業務服務。新安全流程固定使用 database，既有 login OTP 的 database/cache drivers 保留並修正原子性，不讓新功能承擔兩套 driver matrix。
- Public mutations 使用 `/api/v1/auth/account/*`；`/me/*` 維持唯讀。Recovery 使用 `/api/v1/auth/recovery/*` 的獨立受限驗證。
- 新增功能開關及 operational limits 放入 `config/boilerplate.php`，環境可覆寫的值對應 `.env.example`；安全 invariants 不做可關閉選項。恢復碼固定每批 8 組，各至少 128-bit entropy，不另增數量設定。
- 沿用標準 response envelope；Phase 0 固定本功能所需的 error codes，不順帶重做全站錯誤系統。

Email change 與 recovery 各自有 feature gate；關閉 self-service email change 不隱含關閉 recovery。關閉功能時拒絕其 initiation/resend/completion；本人/admin 的取消與撤銷仍可用，recovery grant 在停用後只能取消自己的 pending request。Security OTP gate 只控制該驗證方式，不影響 logout-all 或版本檢查。

## 2. 已採納的共用契約

### 2.1 資料與持有權

| 資料 | 變更與責任 |
|---|---|
| `users` | 新增 `auth_version`；`password` 可為 null。新 OTP/social 帳號不填隨機密碼；非 null 表示有本機 credential，不新增 `password_set_at` 或永久 unknown state。 |
| Sessions | 登入時保存對應 user/guard 的 `auth_version`，protected requests 比對版本。 |
| 既有 login OTP | 保留兩個 drivers；用途固定為 login，code 只存 hash，驗證與消耗須原子化；不得拿 login code 驗證安全 mutations。 |
| Database security challenges | 沿用 `otps` table 擴充 purpose、challenge ID、user、必要 target/context、attempts、expiry 與 consumed state；只供已登入帳號的敏感驗證。 |
| `account_email_changes` | 僅支援 self-service email change 與 recovery 兩種 request kind；保存 user、old/new email、auth version、initiating context 或 recovery grant hash、新信箱 confirmation code hash/attempts/expiry，以及生命週期時間。Recovery retry key hash 與已用碼的關聯僅服務該次流程。 |
| `account_recovery_codes` | user、batch、code hash、used/revoked timestamps；只存 hash，明文不持久化。 |
| `audit_logs` | 沿用 actor 與 polymorphic target，補正查詢與必要事件；不存 password、OTP、恢復碼、grant、retry key 或完整驗證 URL。 |

API 欄位名稱、索引與 migrations 在 Phase 0 展開；不得藉此加入已排除的人工恢復資料。

### 2.2 撤銷與併發

撤銷服務在 transaction 中鎖定 user、增加 `auth_version`、刪除既有 Sanctum tokens、清除 `remember_token`，使依賴舊版本的 challenges/requests 失效。舊 session 缺少版本時要求重新登入，不自動採用目前版本。

Password/OTP/social login、registration 與 token issuance 遵守同一 user-state/version 邊界。驗證與建立登入之間發生撤銷，不得以舊驗證結果在撤銷後建立可用登入。保證撤銷完成後的新請求不能使用舊登入；不宣稱回溯取消已進行中的業務副作用。

Ban、password setup/change/reset、email change/recovery completion、本人 logout-all 與 admin revoke-sessions 共用撤銷服務，包含操作當下登入。被取消的安全請求與已使用碼不因 unban 或重試而復活。

### 2.3 直接敏感驗證

不發行通用 reauth proof，也不建立 `/reauth` endpoint。需要敏感驗證的 initiation 直接提交 `current_password`，或專用 `challenge_id + challenge_code`；驗證與該業務 mutation 在同一受控 transaction 邊界內完成。OTP challenge 綁定 user、initiating session/token、purpose、目標內容與 auth version，跨用途或換目標無效。

Public security OTP 建議有效 10 分鐘、每 challenge 最多 5 次猜測，並疊加 account/IP 的驗證與寄送限流；重送不重置帳號猜測額度。發碼入口為 `/api/v1/auth/account/security-challenges`，只接受明確支援的 purpose 與目標欄位，不接受任意 recipient。

Current password 只在 password login 啟用且帳號有本機 credential 時作 public 敏感驗證。Old-email security OTP 使用獨立的 account-security 開關，不依賴 login OTP 開關，讓 social-only 使用者仍能維護帳號。Admin 敏感操作驗證 admin 自己的 current password，遵守現有 admin password authentication 政策，與 public password-login 開關分離。

Email change 建立時驗證原帳號並綁定 initiating context；完成時使用同一登入 context 加新信箱 confirmation，不重複索取已消耗 OTP。新信箱可採手動輸入 confirmation code，讓使用者在 email app 讀碼後回原 client 完成，不要求新增跨裝置 framework。

### 2.4 內部帳號政策

以共用 predicate 判定 protected internal account：預設有 `admin` role；採用專案可透過既有 role/permission 設定擴充。未來若引入 `console.access`，須同步納入 predicate，不在本次預建該 permission 或 console registry。

| 入口／操作 | Internal account 政策 |
|---|---|
| Public 正常 password/OTP login、已綁定 social login | 維持一般產品登入資格，不建立 admin token 或提升權限。 |
| Public forgot/reset password、首次 password setup、password change、email change、social link/unlink、恢復碼產生與 recovery | 拒絕 credential replacement/新增登入因素；既有 public routes 一起套用，不能只擋新增 endpoints。公開 forgot/recovery 回應不洩漏 protected 身分。 |
| Social callback 依相同 email 附加新 provider identity | 禁止；所有既有帳號改走 explicit linking，internal account 不以 public flow 執行。 |
| 本人安全摘要、logout-all | 允許；只撤銷本人存取，不提升權限。 |
| Admin 安全摘要、寄送既有 email 驗證信 | 有對應 permission 可操作 internal target；不一律封鎖。 |
| Admin revoke-sessions、取消 pending security request | 有對應 permission、actor current password 與 reason 可操作 internal/inactive target，也允許 self-revoke；不更改 target roles/active/identity。 |
| Admin send-password-reset | Protected 或 inactive target 拒絕；不能間接繞過 public broker 的 internal-account policy。 |

每個 credential mutation 在 commit 前重新檢查 protected predicate；target 在 pending 期間升權時不能沿用原授權。影響此 predicate 的既有 role/permission mutations 也須遵守同一 user lock，避免檢查與移轉提交之間的升權競態；僅補必要鎖定，不重做 RBAC 架構。最後管理員的 credential reset、email 修正與 social credential 維護使用受控離線 runbook，包含授權證據、撤銷登入與留痕；本次不新增公開 admin recovery 或人工代辦移轉 API。

### 2.5 Email identity、生命週期與競合

Email 輸入統一 trim、domain 小寫、local part 保留，不刪 `+tag` 或 Gmail dots；lookup、唯一性與 DB 比較語意一致。既有部署先檢查 normalization 衝突，不自動合併帳號。Old/new canonical email 相同時不建立移轉請求。

同一 user 同時只允許一個有效 email 移轉請求，self-service 與 recovery 共用限制：

- 相同 initiation 的安全重試沿用原 request；不同目的或不同種類的 initiation 回傳 `409 security_request_pending`，不取代、不消耗第二個恢復碼。
- 本人有效登入或有權 admin 可明確取消；recovery grant 可取消自己的 pending recovery。未登入且無 grant 者等原 request 最長 30 分鐘到期，不提供無證明的覆寫入口。
- Initiation、confirm、cancel、expiry、ban、credential mutation 與撤銷以同一 user lock 序列化；cancel/revoke 若先完成，舊確認必須失敗；confirmation 若先完成，後續取消不得還原 email。
- Final commit 再檢查 new email 唯一性；不同 users 可 pending 相同地址，最終最多一個成功，不先永久占用。

Email 變更保留同一 user ID、資料 ownership、roles 與既有 provider ID links。原 email 日後註冊只能建立不同 user，不是 alias，不可取回原資料；不保存可登入的歷史 email aliases。

### 2.6 通知與 audit failure 政策

確認憑證必須單次使用、有期限並綁定 request/user/new email/auth version。新信箱 code 保存在移轉 request 的 hash 欄位，與 old-email security challenge 分開；沿用最多 5 次猜測及 account/IP 限制，重送不重置總猜測額度。GET/郵件掃描不消耗憑證、不變更 email；以 POST 完成。API 不返回寄往新信箱的 confirmation code。避免 logging 驗證 URL，client contract 說明 no-store、referrer 與 secret handling。

Mail 在 commit 後派送，地址捕捉 old/new 快照，沿用既有 queue retry/failed-job 能力；通知失敗不回滾已完成的安全變更。有效 request 可限流重送，旋轉 confirmation code；不新增外部 SMTP 依賴。含驗證碼的持久 queue payload 須使用框架既有加密能力，不能因業務表只存 hash 就忽略 queue 中的明文；不新增專用金鑰系統。HTTP 重試不重複建立派送工作，不承諾外部郵件 exactly-once delivery。

| 事件 | Audit failure 政策 |
|---|---|
| Email change/recovery completion、恢復碼產生/重建 | 必要 audit 與 mutation 同 DB transaction；寫入失敗不成功，不回傳新碼。新增最小 strict path，不能被 general audit switch、queue 或不同 connection 靜默略過。 |
| Logout-all、ban、revoke-sessions、取消 pending、恢復碼撤銷 | 先確保存取撤銷；audit failure 記錄既有 logger，不阻擋 containment。不增加第二個 queue/outbox 平台。 |
| Password setup/change/reset、重送信等其他事件 | 延用 auth events 與 best-effort audit；failure 不撤回已提交的密碼變更或撤銷。 |

Strict audit 無法使用時，ownership-changing 功能 fail closed；仍保留撤銷存取的操作能力。

Containment 的 best-effort audit 在撤銷 transaction 成功 commit 後執行，避免同 connection 的 audit SQL failure 讓整個 transaction abort；記錄失敗不回滾已完成的撤銷。

## 3. Phase 0 契約與交付準備

依賴：已採納的第 9 節決策。交付 API schemas、error/permission 清單、資料索引、limits 與 migration/runbook 規格，不重新開啟已確認的範圍決策。

### 實施方案

1. 依第 2 節展開輸入、輸出、validation、authentication、直接驗證、feature gate 與 transaction 邊界；password/OTP/grant/retry key 均列入 secrets redaction。
2. 固定 account/IP limits、request/challenge retention、通知事件與 conflict/retry 回應；辨識會改變既有行為的 social auto-link 與 internal public-reset policy。
3. Fresh install 採乾淨 nullable-password 模型；既有部署單獨列人工遷移程序、無法推斷來源的 hash 保留方式與保守 unlink 規則，不增加永久 unknown state。
4. 將 Phase 1、Phase 2、Phase 3、Phase 4 拆為可獨立 review/驗收的交付；Phase 3 僅取消 email request 的操作依賴 Phase 2，其餘不依賴 email change 或 companion auth migration。

### 驗收標準

- P0-01：每個新 endpoint 都有 auth/permission、直接驗證、feature gate、schema、成功/失敗與副作用規格；不存在通用 proof endpoint 或 admin session migration 前置。
- P0-02：Internal-account policy 涵蓋既有 credential replacement routes；有離線維護流程，public login 不產生 admin credential。
- P0-03：所有 request 競合、response-loss retry、通知與 audit failure 分支均對應 acceptance case；沒有未定的授權規則。
- P0-04：Fresh install 與選擇升級的既有部署分開規範，列明重新登入與 breaking changes，不猜測 hash 來源、不預建人工恢復。

## 4. Phase 1 安全基礎與既有缺口修正

依賴：Phase 0。可獨立交付，不依賴新 email/recovery 資料表。

### 實施方案

- 補 active-account/version enforcement、共用撤銷服務、所有 web login/register/OTP/social session rotation 與真實 admin PAT 邊界檢查；本人 logout-all 只需有效登入、CSRF/限流，不要求額外 reauth。
- 新 OTP/social 帳號使用 null password。Password registration/setup/change/reset 維護本機 credential；setup 僅適用 null password，需 old-email security OTP，成功後撤銷全部登入並寄送變更通知；non-null 走 current-password change 或正式 reset。
- 現有 password change 直接驗證 current password；重設／setup endpoints 受 password feature gate、internal-account policy、password policy 與限流控制。
- Social 已有 provider ID link 時正常登入；未綁定且 email 已存在時不自動附加 identity，引導登入原帳號後 explicit linking。Email 不存在時保留既有安全的新帳號建立政策。
- Explicit link/unlink 必須驗證原帳號。OAuth state 綁定 link purpose、user、provider、發起 context 與 auth version，callback 再檢查；不要求預知 provider subject，不把 provider callback 當作原帳號 reauth。
- Unlink 後至少剩一個已啟用的正常登入途徑；恢復碼不算。若唯一 fallback 是 password，本次必須證明 current password，避免 legacy 隨機 hash 被誤算成可用途徑。
- Security challenge 固定 database；既有 login OTP 兩個 drivers 補 hash 儲存、用途隔離及原子消耗。Cache mode 以其 lock/atomic primitive 驗證，不能以 get 後 forget 代替。
- 修正 forgot-password 帳號存在性洩漏、per-user audit actor/target 查詢，建立第 2.6 節所需最小 audit 路徑。

新增 API，prefix 為 `/api/v1/auth/account`：

| Method | Path | Authentication 與用途 |
|---|---|---|
| `GET` | `/security` | 本人有效登入，回傳無秘密的安全摘要。 |
| `POST` | `/security-challenges` | 本人有效登入，向目前已驗證 email 寄送綁定 purpose/target 的安全 OTP。 |
| `POST` | `/logout-all` | 本人有效登入，撤銷全部登入，不需直接敏感驗證。 |
| `POST` | `/password` | Null password、功能開啟、非 internal，直接驗證 old-email security OTP 後設定本機密碼。 |

### 驗收標準

- P1-01：兩個獨立 Web sessions、兩個 PAT 及 remember-me 在 ban/reset/change/setup/logout-all 後皆失效；unban 不復活舊登入；新請求也拒絕 inactive user。
- P1-02：撤銷與 password/OTP/social login、token issuance 併發時，不得以舊驗證建立可用登入；包含 admin PAT，logout-all 成功後執行者也登出。
- P1-03：新 passwordless 帳號沒有假密碼；setup 只能操作 null password，錯誤/跨用途 OTP、password feature 關閉及 protected account 都拒絕。成功時 hash 正確、舊登入失效、通知不含密碼。
- P1-04：已有 provider ID 正常登入；相同 email 的未綁定 identity 不自動合併；explicit link 缺少原帳號驗證或 state context/version 不符時失敗。
- P1-05：Unlink 不移除最後可用登入途徑；legacy non-null 隨機 hash 不會僅因存在而通過 password fallback，current password/OTP/social feature 組合各自驗證。
- P1-06：Security challenge 跨 user/context/purpose/target/version/expiry 無效；database/cache login OTP 均單次原子消耗。重送及換 IP 不重置 account/challenge 限制。
- P1-07：Public password replacement/internal social linking 被共用 policy 擋下；forgot-password 對不存在、protected、inactive 帳號使用一致外部回應，不洩漏分類。
- P1-08：Audit history 同時包含本人操作及其他 admin 對該帳號的操作；actor 正確。模擬同 DB connection 的 audit SQL failure，logout-all/ban/撤銷仍已 commit，並留下 logger failure。
- P1-09：OTP-only、password-only、social-only，以及關閉 login OTP 但開啟 security OTP 的組合，都能完成其支援的維護；缺少可用驗證方式時明確拒絕、不自動降級。

## 5. Phase 2 安全更換 email

依賴：Phase 1。Deployment feature 預設開啟；不依賴 admin cookie/session 改版。

### 實施方案

1. 已登入、非 internal 使用者提交 new email 加 current password 或 bound old-email security OTP；在建立 request 的 transaction 中直接驗證，不另取得 proof。
2. 建立有效 30 分鐘的 pending request，綁定 initiating context 與 auth version，向新 email 寄 confirmation code；舊 email 仍是正式地址並收到請求通知。
3. 使用者回原 client，提交 request ID 與新信箱 code。只憑新信箱 code 不能移轉，必須仍持有原發起登入 context；不要求舊信箱額外核准。
4. Commit 前重新檢查 active/internal policy、版本、expiry、唯一性與 request state；原子更新 email/verified timestamp、完成 request、撤銷登入與舊安全憑證、寫入 strict audit。
5. 向 old/new email 快照寄送完成通知，要求以新 email 重新登入；user ID、資料 ownership、roles 與 social provider IDs 不變。

Social-only 使用者以 old-email security OTP 維護；同時失去信箱且無可用 password 時，使用 Phase 4 的預存恢復碼。原生 provider reauth 不納入本次。

API prefix 為 `/api/v1/auth/account`：

| Method | Path | 功能 |
|---|---|---|
| `POST` | `/email-change` | New email + 直接敏感驗證；相同 context/目標的網路重試回原 pending request，不重複消耗 OTP 或寄信。 |
| `GET` | `/email-change` | 本人 pending 狀態，不回傳確認碼或其他秘密。 |
| `POST` | `/email-change/resend` | 發起 context 限流重送，旋轉新信箱 code；不延長原 request 期限。 |
| `POST` | `/email-change/confirm` | 發起 context + request ID + new-email code，完成變更。 |
| `DELETE` | `/email-change` | 本人有效登入明確取消 pending email/recovery request；不還原已完成 email。 |

### 驗收標準

- P2-01：Password/old-email OTP 兩條路徑皆可完成；確認前正式地址不變，完成後新地址已驗證、全部舊登入失效。原信箱不需能收信的 password path 可成功。
- P2-02：僅 session、僅 new-email code、他人 request、另一 context 或錯誤 purpose 均不能完成；GET 不改資料。Email app 讀碼後回原 client 可完成。
- P2-03：過期、取消、重送舊 code、ban、password mutation、logout-all 或 target 升為 internal 後，舊 request 不可完成；strict audit 失敗使 identity mutation 回滾。
- P2-04：兩 users 搶同一 email 最多一個成功；confirm/cancel/revoke/內部角色升權併發遵守鎖定順序，無部分更新；升權先提交則 confirmation 拒絕。不同 initiation 遇有效 pending 回 409，不取代原請求。
- P2-05：Initiation 回應遺失後，同 context/目標重試取得原 request，不重複寄信或消耗 OTP；completion 重試不再次變更、撤銷或通知，必要時以一般登入確認結果，不提供舊 session 的持續帳號存取。
- P2-06：所有 auth flows 使用相同 normalization/unique 語意；相同 canonical email 不建立請求。舊 email 日後註冊取得不同 user ID，不能取得原檔案、devices 或其他資料。
- P2-07：原 password-reset tokens、login/security OTP 與其他 pending requests 均失效；social IDs ownership 不變。寄信失敗可重試，延遲 queue 寄到捕捉的 old/new 地址，完成通知失敗不還原 email。

## 6. Phase 3 Admin 最小安全維護

依賴：Phase 1；只有 pending-request cancellation 依賴 Phase 2。沿用現有 admin Bearer transport，不等待 companion foundation/UI，Phase 4 也不依賴本階段。

### 實施方案

在 `/internal/admin/v1/users/{user}` 下增加明確操作，不新增任意 email/password/verified timestamp update endpoint。所有 endpoints 都需現有 admin authentication/access checks 與 feature permission；RBAC 關閉時不得略過 permission 放行新 endpoints。

| Method | Suffix | Permission | 額外驗證及用途 |
|---|---|---|---|
| `GET` | `/security` | `users.security.read` | 安全摘要；internal/inactive target 可讀。 |
| `POST` | `/revoke-sessions` | `users.sessions.revoke` | Actor current password + reason；internal/inactive target 及 self-revoke 可操作，不 ban。 |
| `POST` | `/send-verification` | `users.auth_notifications.send` | Permission + 限流，寄目前登記 email；不強制 reason/reauth，inactive target 拒絕。 |
| `POST` | `/send-password-reset` | `users.auth_notifications.send` | Permission + 限流，沿用 broker/feature gate；protected/inactive target 拒絕，不要求 reason/reauth。 |
| `DELETE` | `/email-change` | `users.security_requests.cancel` | Actor current password + reason，明確取消 pending request；internal/inactive target 可取消。 |

Response 不含任意 recipient、password、verification code 或 credential；actor password 只驗證、不儲存。安全摘要只回本機 credential 是否存在、驗證狀態、provider names、pending 狀態及已交付功能的 metadata。

PAT 與 Web session 數量分開；driver 無法列舉時回 unavailable/null，不回假零、不新增 session registry，也不把 push devices 當登入。Phase 4 未交付或停用時 recovery metadata unavailable。Subject audit history 包含操作者與目標，不混用 actor filter。

### 驗收標準

- P3-01：Anonymous、public token/session、缺少明確 admin ability、role 或 feature permission，以及 RBAC 關閉時逐一遭拒；沒有新增 admin session/confirm endpoints。
- P3-02：Revoke/cancel 缺少正確 actor password 或 reason 時拒絕；internal/inactive target 與 self-revoke 按表可用。成功撤銷後舊登入失效，target roles/active/identity 不變。
- P3-03：通知重送只需 permission/限流，不接受任意 recipient，也不回傳 token；protected target 不能收到 public password-reset link，inactive target 拒絕發信。
- P3-04：取消先提交則舊 request/grant/code 無效；confirmation 先提交則取消不還原 email。權限/target policy 在 mutation 邊界重新檢查。
- P3-05：成功操作記錄 actor、target、event、context 及適用 reason；audit failure 不阻止 revoke/cancel，logger 可診斷，敏感輸入不進 log。
- P3-06：不同 session drivers 的數量欄位不誤導；未啟用 recovery 不查不存在資料表、不暴露秘密，subject history 可追蹤其他 admin 的維護。

## 7. Phase 4 恢復碼與自助恢復

依賴：Phase 1/2，不依賴 Phase 3。Deployment feature 預設開啟，使用者主動產生才啟用；internal 帳號排除。

### 7.1 產生與生命週期

Verified email、有效登入及直接敏感驗證後可產生/重建固定 8 組碼，每組至少 128-bit CSPRNG entropy，分組顯示以便輸入。明文只在建立回應顯示一次，response no-store；hash 儲存，列表只給啟用/剩餘數，無重新讀取明文功能。

產生/重建需要 strict audit；重建原子使舊批及衍生 pending recovery 失效。撤銷需要有效登入與直接敏感驗證，同樣使舊批/衍生流程失效，但屬 containment，不因 audit failure 阻擋。產生、重建、撤銷與碼成功兌換啟動 recovery 時，向既有 email 寄安全通知，內容不含碼；完成恢復另寄 old/new 通知。相同 initiation 重試不重複派送，已用碼不復活。

### 7.2 開始與安全重試

Client 在第一次開始前以 CSPRNG 產生並保留至少 128-bit 的 `retry_key`，只用於該 recovery request；不得把它當一般 user credential。提交原 email、恢復碼、new email 與 retry key。Server 成功驗證後鎖定 user/碼，原子消耗一碼、建立 30 分鐘 request、保存 retry-key hash 和碼/request 關聯、簽發短效 opaque recovery grant，向新 email 寄確認碼。

開始不改 email、不解禁、不撤銷正常登入，也不要求原信箱可用。有效 pending 存在時遵守第 2.5 節：不同 initiation 回 409 且不消耗另一碼。

若第一次回應遺失，相同碼 + 相同 retry key + 相同目的地址，在原 pending 有效期內可取得同一 request 與重新簽發的 grant；只旋轉 grant hash，不再消耗碼或寄確認信，舊 grant 隨即失效。Client 序列化重試，以最新 grant 繼續。僅有已用碼、不同 key/目標，或已取消/過期請求均不得補發 grant。這是此 endpoint 的固定重試分支，不建立通用 idempotency 平台，也不儲存 plaintext grant。

### 7.3 完成與帳號密碼政策

Grant 只由 recovery endpoints 的獨立 middleware 驗證，不存進 `personal_access_tokens`，不建立 user/admin session；client 回原流程提交 grant + new-email code 完成。

| 帳號原有狀態 | 完成時處理 |
|---|---|
| Password 為 null | 維持 passwordless；即使全域 password login 開啟，也不要求或自動新增 password。 |
| 有本機 password，且 password login 開啟 | 必須設定符合 policy 的新 password，舊 password 失效。 |
| 有本機 password，但 password login 關閉 | 清除舊 password；不要求設定新 password。日後重新啟用登入方式時由使用者自願 setup，不復活舊 credential。 |

上述狀態取自帳號本機 credential，在 completion transaction 內再檢查；中途 password mutation 會改版本，使舊 request 無效。驗證與新 password validation 全通過才提交，錯誤輸入不提前消耗新信箱 code。

開始前及完成時都檢查恢復後至少保留一種已啟用的正常登入方式。維持 passwordless 的帳號需要 OTP login 或已綁定且啟用的 social provider；沒有可用方式時明確拒絕，開始前不消耗碼，不以強迫新增 password 解決錯誤設定。

完成時原子更新 email/verified timestamp、處理 password、撤銷既有登入、整批舊恢復碼與舊安全請求、寫入 strict audit，再寄 old/new 完成通知。保留 provider ID links，不改 roles/active，不自動登入。對已完成 request，持相同有效期內的原 grant 重試只可取得 terminal completed acknowledgement，不改資料、不接受新目標、不重複通知、不取得 user 權限。

過期或取消後，已消耗碼不復活；有剩餘碼可明確開始新流程。恢復成功後重新登入並完成敏感驗證，才建立新一批。Provider compromise 另行處置，email recovery 不承諾清除外部 provider 風險。

### 7.4 API

| Method | Path | Authentication 與用途 |
|---|---|---|
| `POST` | `/api/v1/auth/account/recovery-codes` | 有效登入、verified email、直接敏感驗證，產生/重建。 |
| `DELETE` | `/api/v1/auth/account/recovery-codes` | 有效登入、直接敏感驗證，撤銷整批。 |
| `POST` | `/api/v1/auth/recovery/start` | 原 email、碼、new email、retry key；只操作既有帳號。 |
| `POST` | `/api/v1/auth/recovery/resend` | 有效 grant，限流旋轉並重送確認碼，不延長 request 期限。 |
| `POST` | `/api/v1/auth/recovery/complete` | 有效 grant、新信箱 code 與必要新 password。 |
| `POST` | `/api/v1/auth/recovery/cancel` | 有效 grant，只取消自己的 pending recovery。 |

驗證失敗使用一致的 `invalid_recovery_credentials`，涵蓋不存在、inactive/protected、未啟用、錯誤/已用碼；只有證明碼或合法 retry 持有權後才可回 pending conflict/status。驗證 account/IP/challenge 限流與 timing controls，不能僅限 IP；公開失敗不改帳號、不建立 user。

### 驗收標準

- P4-01：無原信箱及原登入者，可用預存碼、新信箱完成恢復；無預存碼不能憑新信箱取帳號。OTP/social-only 帳號恢復後 password 仍為 null；已有 password 者依第 7.3 節處理。
- P4-02：恢復碼明文只顯示一次；業務表/log/audit/cache 無碼、grant 或 retry key 明文，含確認碼的 queue payload 已加密。重建/撤銷使舊批與其 pending 流程失效；四種生命週期安全通知均不含碼/grant。
- P4-03：同一碼併發最多建立一個 request；相同 request completion 只提交一次。不同 initiation 遇 pending 不消耗另一碼，重送/取消/expiry 的結果一致。
- P4-04：故意丟棄 start 回應後，同碼/key/目標重試得到原 request、新 grant，沒有第二次消耗或寄信，舊 grant 無效；僅已用碼或錯誤 key 不可恢復 grant。
- P4-05：丟棄 completion 回應後，原 grant 只能查得 terminal acknowledgement，不能再次修改 password/email、通知或取得登入；取消/過期 request 不復活。
- P4-06：Grant 對 `/me`、files、password change、social linking、恢復碼產生、admin API 全部無權限，無 Sanctum fallback 或 guard 混淆；跨 user/目標/request 失敗。
- P4-07：Inactive/protected account 不可開始或完成；pending 期間 ban、升權、password mutation 或 auth version 改變，完成即失敗。恢復不解禁、不改角色、不自動登入。
- P4-08：未確認新信箱、錯誤 grant/code、新 password validation 失敗或 strict audit failure 都無部分 identity mutation；可重試錯誤輸入但不繞過限流。
- P4-09：完成後舊 sessions/PAT/remember-me、舊 password、恢復碼、reset/OTP/pending 請求失效，provider ID links 保留；失敗回應不透露帳號分類，通知寄到 old/new 快照且可 retry。
- P4-10：Passwordless 恢復後仍有已啟用 OTP 或 linked social 可登入；設定無可用方式時開始不消耗碼、完成不提交。Email change/recovery/安全 OTP 各 gate 獨立，停用後 confirmation 不可完成，但仍可取消／撤銷。

## 8. 驗證、遷移與交付要求

### 8.1 測試與證據

- 每個 acceptance ID 對應具名 PHPUnit test 或必要整合步驟。Service tests 覆蓋分支、轉換、失敗與 rollback；API feature tests 包含 auth/permission、validation、response、持久副作用與 secrets absence。
- Session 測試用兩個獨立 cookie jars 與真實 HTTP/session persistence，PAT 用實際發行 tokens；不能只靠 `actingAs` 證明跨 request 撤銷。包含 CSRF、rotation、版本失配與 public/admin credential separation。
- SQLite 保留快速 tests；PostgreSQL 用多 connections/requests 控制競態，驗證 row lock、唯一性、撤銷/issuance、confirm/cancel 與碼消耗。不能用 SQLite `:memory:` 宣稱證明跨 process atomicity。
- 新安全流程只測 database；既有 login OTP 兩個 drivers 仍需等效測試，cache lock/atomicity 以明列的實際支援 store 驗證，不新增新流程的 driver matrix。
- Mail/queue 以 fakes 驗證地址、次數與 after-commit，另演練 worker delivery failure/retry；外部 SMTP/OAuth 不作自動測試依賴。
- API-only 交付不包含 UI E2E；後續 UI 接入須補 Playwright reauth/email change/recovery/permission-denied journeys。本次仍需驗證原 client 手動輸入信箱 code 的 HTTP contract。
- 執行相關 tests、既有 PHP CI matrix、改 PHP 時的 Pint、Scribe OpenAPI generation/schema review。每批記錄 acceptance-ID 對照命令與結果、支援組合及未驗證項目，不以測試總數代替驗收。

### 8.2 Fresh install 與既有部署

Fresh install 直接採 nullable password，不增加歷史來源狀態。實作改動需有 migrations，但不提供所有分叉專案的自動升級承諾。

既有部署若選擇升級，另附 runbook：

1. 先盤點 email normalization 衝突與既有 identities，保留所有無法判定來源的 password hashes；只以可信紀錄或使用者證明處理既有 passwordless 資料，不由 hash 外觀猜測或批次清空。
2. 遷移未完成時，non-null 只能表示 credential 存在；依賴 password 作唯一 unlink fallback 時必須當次驗證。無法證明者保留 link，透過正常 OTP/reset 維護，不引入永久 unknown state。未分類 legacy 帳號若進 recovery，保守按既有 non-null credential 政策處理，runbook 明列可能需重設 password 的影響。
3. 切換 auth version 時舊 sessions 失效，舊 PAT 刪除；協調停止舊版 app/worker issuance，不允許混版節點略過 enforcement。更新 internal public-reset、explicit social linking 等 breaking semantics 的 release notes。
4. 新功能先關閉完成部署及 migrations，再驗證 callback/client contract、queue 與 policy 後逐批開啟。Internal 管理員離線維護流程先可用，才關閉其既有 public credential replacement；內部角色升權前確認有可用本機 password，因現有 admin login 只支援 password，不自動產生假 credential。
5. 回退先關閉新 initiation/completion、取消未完成 requests/grants、保留必要資料；不復活碼/登入、不自動還原已確認 email。舊程式不支援 nullable password/version 時採相容版本或 forward fix，不直接 code rollback 或執行破壞性 down migration。
6. 固定 expired request/challenge/code retention 與 prune；保留必要 audit。清理 task-created DB/servers/fixtures，記錄保留證據與清理結果。

第一版新安全流程驗證範圍為 SQLite 與 PostgreSQL；其他 DB、session driver 或既有 cache OTP stores 不由單一環境測試推定支援，需在交付文件清楚界定。Session version 設計不依賴 driver，但實際驗證的 transports/stores 仍列明。

### 8.3 每批交付與結案

交付 implementation、migrations/factories、tests、generated OpenAPI、config/env examples、相關功能文件、release notes、必要 runbooks 與 acceptance 證據。各階段完成時更新現有 auth/OTP/social/audit 文件，不維持衝突的平行規格。

當期 criteria 通過、未驗證組合明確界定、fresh-install 及適用的 upgrade/rollback 演練完成才標記 verified。Phase 3 可分先完成摘要/撤銷/通知，再整合 Phase 2 cancellation；未交付子項須保留狀態，不宣稱整階段完成。全部約定範圍完成後，將長期規則轉入功能文件、確認未做事項另案或已移出，再關閉此計畫。

## 9. 已採納決策

使用者已於 2026-11-01 採納審查推薦，並另行授權完成 Phase 0／Phase 1 及相關測試；Phase 2–4 與部署未授權。以下為已確認設計約束。

| ID | 決策 | 已採納方案 |
|---|---|---|
| D1 | Admin foundation | 沿用現有 Bearer transport，只補必要 permissions 和直接 actor password 驗證；companion cookie/session 改版另案，不建立 confirm window。 |
| D2 | Internal accounts | 公開 credential replacement/recovery 與自動 social linking 受共用 policy 限制；一般安全讀取、通知與撤銷依操作權限處理；提供受控離線維護 runbook。 |
| D3 | 僅剩 password | Current password 直接驗證 + 新信箱確認，舊信箱通知，不強制舊信箱核准。 |
| D4 | 恢復後 credentials | 全部登入與舊批恢復碼失效；依個別帳號處理本機 password，passwordless 維持；social links 保留。 |
| D5 | 預設與碼形態 | Email change/recovery codes 功能可用，使用者主動 opt in；固定 8 組各至少 128-bit。人工協助恢復移出本次，不預建功能。 |
| D6 | 舊資料 | Fresh install 採乾淨 nullable model；既有部署人工 runbook 保留 hash、不猜來源，不新增永久 unknown state。 |
| D7 | 支援範圍 | 新安全狀態固定 database；session version 保留；SQLite 快速測試 + PostgreSQL 併發驗收。既有 cache login OTP 修正但不延伸新流程 driver matrix。 |
| D8 | 分批交付 | Foundation → email change 與最小 admin 維護 → recovery codes；admin 最小操作不等待 companion，人工恢復不在交付範圍。 |

## 10. 參考依據

- [Authentication 現況](authentication.md)、[OTP](otp.md)、[Social auth](social-auth.md)、[Email verification](email-verification.md)、[Audit](audit.md)。
- [Laravel Sanctum 13.x](https://github.com/laravel/docs/blob/13.x/sanctum.md)、[Authentication](https://github.com/laravel/docs/blob/13.x/authentication.md)、[Queries](https://github.com/laravel/docs/blob/13.x/queries.md)、[Mail](https://github.com/laravel/docs/blob/13.x/mail.md)。
- [OWASP Authentication](https://cheatsheetseries.owasp.org/cheatsheets/Authentication_Cheat_Sheet.html#secure-federated-account-linking)：敏感操作與 explicit federated linking。
- [OWASP Email Validation and Verification](https://cheatsheetseries.owasp.org/cheatsheets/Email_Validation_and_Verification_Cheat_Sheet.html)：email identity 與變更保護。
- [NIST account recovery](https://pages.nist.gov/800-63-4/sp800-63b.html#account-recovery)：保存式恢復碼的隨機性、hash、限流與通知。本文不宣稱特定 AAL 或完整 NIST compliance。

## 11. Phase 0 已固定的交付契約

Phase 0 固定下列 HTTP/data contracts；這些契約不代表 Phase 2–4 endpoints 已實作。現行 Phase 1 以 [Account Security](account-security.md)、Form Requests 與 generated Scribe OpenAPI 為行為依據。

### 11.1 共用形狀與識別

- Public account endpoints 使用既有登入；Web 仍需 first-party cookies/CSRF，App 用 PAT。所有 IDs 為 ULID；所有時間為 ISO 8601 UTC。JSON 成功使用現有 `data`／`message` envelope。
- 敏感驗證欄位固定為 `current_password`，或 `challenge_id` 加 `challenge_code`，兩者互斥。OAuth provider 的 `code` 與 account `challenge_code` 不共用欄位；link callback 的 `state` 必填。
- Phase 1 purpose 為 `password_setup`、`social_link`、`social_unlink`；social purpose 另需已啟用的 `provider`。Email change／恢復碼 purpose 只在對應後續階段開放，Phase 1 不預先接受。
- 本功能 domain failures 使用 `message` + `error_code`；表單錯誤維持 422 `errors` map，未登入/已撤銷 401、policy denial 403、關閉 endpoint 404、pending conflict 409、invalid proof/code 422、限流 429。Phase 1 完整 codes 見現行功能文件。

### 11.2 Phase 2–4 API 契約

| 範圍 | Input 與 authentication | 成功結果及限制 |
|---|---|---|
| `POST /auth/account/email-change` | `new_email` + 直接敏感驗證；有效原登入 | `data.request_id/status/expires_at`；建立時持有權綁定 context，重試同 context/目標沿用 request。 |
| `GET /auth/account/email-change` | 有效本人登入 | `data` 為 null 或本人 `request_id/status/new_email/expires_at`，不回確認碼。 |
| Email change `resend/confirm/DELETE` | `request_id`；resend/confirm 為發起 context，confirm 另需 `confirmation_code`；DELETE 可由本人有效登入取消 | Resend/DELETE 回 message；confirm 成功回 message 並要求重新登入，不發 token。Code 與 request 單次使用。 |
| Admin `/security` | 明確 admin PAT + `users.security.read` | 安全 metadata；未可用欄位回 unavailable/null。 |
| Admin `/revoke-sessions`、`DELETE /email-change` | 對應 permission + `current_password/reason`；取消另需 `request_id` | 只撤銷存取或 pending request，不改 roles/active/identity；audit after commit。 |
| Admin notification endpoints | 對應 permission；不用 reason/reauth，限流 | 寄目前登記地址；不接受 recipient，不回傳 broker token。 |
| `POST /auth/account/recovery-codes` | Verified email + 直接敏感驗證 | `data.codes` 固定 8 組、`data.remaining`；no-store，重建使舊批失效。 |
| `DELETE /auth/account/recovery-codes` | 有效登入 + 直接敏感驗證 | Message；撤銷舊批與衍生 pending，不返回碼。 |
| `POST /auth/recovery/start` | `email/recovery_code/new_email/retry_key`；無一般登入要求 | `data.request_id/recovery_grant/expires_at`；retry key 至少 128-bit，合法 retry 旋轉 grant、不再消耗碼或派信。 |
| Recovery `resend/cancel/complete` | `request_id/recovery_grant`；complete 另需 `confirmation_code`，原有且啟用 password 的帳號另需 `password/password_confirmation` | Resend/cancel 回 message；complete 回 completed acknowledgement，不發 user/admin token。Passwordless 不接受附帶新增 password。 |

所有 `/auth/*` public paths 前綴為 `/api/v1`；admin paths 前綴依 Phase 3 表。新信箱 code 與 login/security OTP 用途隔離。Client 不保存 general user credential 作 recovery grant，也不把 grant/retry key 放入 URL 或 logs。

### 11.3 限制、索引與生命週期

- Security challenge 預設 10 分鐘、每碼 5 次；account issue 3 次／10 分鐘、verify 10 次／10 分鐘。HTTP IP 與 account buckets 見現行文件，兩層限制同時成立。
- Email 移轉／recovery request 固定最多 30 分鐘；resend 不展延期限，新信箱碼最多 5 次猜測並疊加 account/IP 限制。重試不重置額度。
- `users.auth_version` 預設 0；nullable password 沒有永久 unknown metadata。`otps` 唯一索引為 `(identifier, purpose)`，user foreign key cascade；security identifier 包含 user/context/purpose/target，state identifier 為 opaque state 的 hash。
- 後續 `account_email_changes` 索引 user/status 與 expires_at，以 user row lock 管理唯一 active request；保存 confirmation digest、猜測額度、grant/retry digest 及必要碼關聯，不含人工恢復欄位。`account_recovery_codes` 依 user/batch 查詢，碼以高熵值的 digest 比對。
- Phase 1 OTP/state/security records 過期 24 小時後每日 prune。後續移轉 request／批次撤銷紀錄於終止且原 expiry 超過 24 小時後 prune；終止前不得刪除 retry/terminal-ack 所需資訊。Audit retention 沿用既有設定。
- Feature off 阻止 initiation/resend/completion；取消及存取撤銷保持可用。Strict audit 只對 identity transfer／碼建立等操作 fail closed；containment audit 必須在撤銷 commit 後執行。

### 11.4 驗收與後續狀態

Phase 0 的四個 criteria 由本節固定契約、現行功能文件與離線維護 runbook 承接；Phase 1 的九個 criteria 必須以具名 feature/service、真實 HTTP 與 PostgreSQL/Redis integration tests 驗證。結果集中記錄於本計畫驗收表，不將後續尚未實作功能標成完成。

## 12. Phase 0／Phase 1 交付與驗收紀錄

2026-11-01：Phase 0 契約完成；Phase 1 implementation 與下列驗收完成。未執行正式資料 migration、部署或外部 SMTP/OAuth 驗證。長期操作規則與離線維護程序已移交 [Account Security](account-security.md)，既有 authentication/social/OTP/audit 文件同步更新；後續 Phase 2–4 保留在本計畫。

### 12.1 Acceptance 對照

下列測試 class 位於 `tests/Feature/Auth/`；`AccountSecurityServiceTest` 位於 `tests/Feature/Services/`，admin tests 位於 `tests/Feature/Admin/`。Phase 0 驗收的是規格完整性，Phase 2–4 的 acceptance cases 尚未執行。

| ID | 結果 | 驗收依據 |
|---|---|---|
| P0-01 | 通過 | 第 4–7、11 節固定 endpoint/auth/permission/schema/side effects；Scribe 產出四個 Phase 1 authenticated account operations，沒有 deferred endpoints。 |
| P0-02 | 通過 | 第 2.4 節與現行功能文件的離線 runbook；`test_internal_credential_replacement_is_blocked_but_product_login_remains_available`、真實 HTTP admin Bearer boundary。 |
| P0-03 | 通過（規格） | 第 2.5–2.6、7.2–7.3 節與 P2/P3/P4 criteria 涵蓋競合、回應遺失、audit 與通知失敗；沒有待定授權決策。Phase 1 的 queue retry／strict audit 分支另有 service tests。 |
| P0-04 | 通過 | 現行功能文件分開 fresh install／opt-in upgrade，列出強制重新登入、hash 保留與回退限制；`test_upgrade_preserves_legacy_hash_and_refuses_unsafe_nullable_rollback` 演練 migration。 |
| P1-01 | 通過 | `AccountSecurityHttpTest::test_two_real_cookie_jars_and_two_tokens_are_revoked` 的五個 cases，各用兩個真實 cookie jars 與兩個 PAT（含 admin ability）；ban case 同時驗證 unban 不復活，並確認 remember token 清空。Inactive API 與 issuance 另有 feature/service tests。 |
| P1-02 | 通過 | `AccountSecurityServiceTest::test_stale_password_authentication_cannot_issue_token_or_create_web_login`、`test_stale_snapshot_cannot_establish_web_session`；PostgreSQL `test_postgres_user_lock_serializes_issuance_and_revocation` 與 `test_snapshot_captured_before_revocation_cannot_issue_after_commit`。所有 login 結果共用 locked session／PAT issuance；含 admin ability 的 stale issuance 遭拒。 |
| P1-03 | 通過 | `AccountSecurityTest::test_passwordless_setup_revokes_every_token_and_clears_old_recovery_material`、`test_setup_validates_password_and_never_overwrites_existing_password` 與 gate/internal cases；既有 App OTP/social creation tests 明確斷言 null password，setup 通知驗證地址及無密碼明文。 |
| P1-04 | 通過 | App/Web social tests 的 existing-provider login、existing-email explicit-link conflict；`test_explicit_social_link_journey_requires_original_credentials_and_single_use_state`、`test_another_context_and_promotion_cannot_complete_link_state`，以及 Web state mismatch cases。 |
| P1-05 | 通過 | `test_unlink_does_not_count_unknown_hash_or_disabled_methods_as_fallback`、`test_unlink_supports_password_otp_and_social_fallbacks_and_rejects_disabled_fallback`；證明 current-password fallback、OTP、已啟用其他 social 與最後途徑拒絕。 |
| P1-06 | 通過 | Challenge failure/resend、跨 token/user/login-OTP、expiry、`test_social_challenge_cannot_change_purpose_or_provider_or_survive_version_change`；PostgreSQL login/security OTP 與 Redis login OTP 跨 process 各只有一個 winner。Account budget 換 IP 仍生效。 |
| P1-07 | 通過 | Internal replacement/promotion cases 與 `test_forgot_password_uses_same_response_for_eligible_missing_inactive_and_internal_accounts`；正常產品登入保留，僅 eligible target 建立 reset token。 |
| P1-08 | 通過 | `AdminAuditLogTest::test_admin_can_view_user_audit_logs` 同時查 actor/target 並保留實際 actor，user detail 一致；actor filter 與 legacy alias 都驗證。SQLite/PostgreSQL 的 audit SQL failure 測試證明撤銷已 commit；strict path 另驗證 disabled/queued/跨 connection/無 transaction 拒絕及 rollback/redaction。 |
| P1-09 | 通過 | `test_unlink_supports_password_otp_and_social_fallbacks_and_rejects_disabled_fallback`、`test_security_email_independent_of_login_otp_and_respects_its_own_gate`，以及 null-password setup/disabled cases；不自動放寬驗證。 |

### 12.2 測試命令、結果與界線

- 完整 suite：PHP 8.3.36／8.4.27／8.5.12 各執行 `php vendor/bin/phpunit --no-progress`。同一 checkout 依序執行，避免既有 `Storage::fake` 目錄互相清除；每個版本 330 個一般 tests、1,016 assertions 通過。另 7 個 opt-in integration cases 在此 suite 中明確 skip，沒有當作成功計入。
- PostgreSQL 17.10／Redis 8.2.8：專用 disposable DB/container 執行 `STARTER_TEST_PG=1 STARTER_TEST_PG_PORT=34560 STARTER_TEST_REDIS_PORT=34561 php vendor/bin/phpunit tests/Feature/Auth/AccountSecurityConcurrencyTest.php --no-progress`；7 tests／40 assertions 通過。只能指定獨占的 `starter_auth_test` 測試資料庫，該測試會 `migrate:fresh`。CI 新增獨立 service job，保留原 PHP matrix。
- 真實 HTTP：`php vendor/bin/phpunit tests/Feature/Auth/AccountSecurityHttpTest.php --no-progress`；包含於完整 suite，獨立 cookie jars、database sessions、真實 CSRF 與 admin transport separation；fixtures 自行關閉 PHP server 並刪除 SQLite。
- Queue：`AccountSecurityServiceTest::test_encrypted_security_mail_job_survives_worker_retry_without_changing_account` 用實際 database queue payload 與 worker 演練先失敗、後成功；驗證 payload 無 code 明文。外部寄達率不屬於此驗收。
- `vendor/bin/pint --dirty`、`git diff --check` 與 CI YAML parse 通過；Scribe OpenAPI 在隔離設定下生成及驗證 58 paths，四個 account operations 均有 authentication。生成時停用 response calls，未連正式資料庫。
- 實測 SQLite、PostgreSQL、database sessions；cache login OTP 的跨 process 原子性實測 Redis，array store 僅作單 process 行為測試。其他 DB/cache/session stores 與實際 OAuth providers/SMTP 尚未驗證，不能據此推定認證或寄達保證。API-only，沒有 UI E2E 交付。

本批次保留的機器可讀結果、測試 logs 與 generated OpenAPI 位於忽略版控的 `.agent-tmp/account-access-phase01/`，供本次 review；重現依據為上述 repository tests、CI 與現行文件，不依賴暫存證據存續。專用 PostgreSQL／Redis containers 及 HTTP/worker processes 於測試後移除，未變更正式部署資料。

### 12.3 剩餘工作

- Phase 2：Email 移轉 table、發起/新信箱確認/取消/重送、唯一性競態、strict completion audit 與通知。
- Phase 3：依 permission 的 admin 安全摘要、revoke-sessions、通知重送及 Phase 2 pending cancellation；本批只修正既有 admin authentication、ban、role lock 與 audit 查詢。
- Phase 4：恢復碼批次生命週期、受限 recovery grant、安全重試與 email recovery；尚未建立相關 tables、permissions 或 endpoints。
- 後續另行授權部署時，依現行 upgrade runbook 盤點 normalization 衝突、協調強制重新登入、驗證 queue/scheduler/client/provider；本次不代執行這些正式環境步驟。
