# Authentication core threat coverage

| Threat | Current control | Remaining work / boundary |
|---|---|---|
| OTP brute force | 5-minute expiry, 5 attempts, HMAC hash at rest | Add CAPTCHA after abuse is observed if the host supports it |
| SMS cost abuse | Per-phone cooldown, per-phone hourly cap, per-IP hourly cap | Provider-side spending alerts and WAF are still recommended |
| Account enumeration | Generic OTP request responses and generic login failure | Registration completion can tell a verified owner that the number is already registered |
| Password database leak | Argon2id when available, otherwise PHP default; unique salts | Protect backups and restrict DB account access |
| SQL injection | PDO prepared statements and native prepares | Keep all future SQL parameterized; identifiers require allow-lists |
| Access token database leak | SHA-256 token hashes only | Does not protect against app/server compromise |
| Access token theft | 10-minute access lifetime, explicit logout, server-side revocation | Token alone can still be used until expiry; add DPoP/device key proof in a later phase |
| Refresh replay | One-time rotation; reuse revokes the associated session | Flutter must serialize refresh calls to avoid accidental concurrent replay |
| Brute-force login | Per phone+IP, per IP and per phone throttles | Add WAF/network-level controls against distributed attacks |
| User/session IDOR | Authenticated identity is derived from the session, not a client-supplied user ID | Every future endpoint must check ownership and role server-side |
| Password reset abuse | OTP limits, one-time code, all existing sessions revoked after reset | Consider notifying the user after a successful reset |
| Transport interception | HTTPS redirect in Apache and optional HTTPS check in PHP | Correct certificate and TLS configuration remain server responsibilities |
| Secret/config disclosure | Private deployment layout and no secrets in Flutter | Do not upload private folders under public_html |
| Error disclosure | Generic API errors, private log file, display_errors disabled | Review logs and rotate them; never log tokens or OTPs in production |
| Request flooding | Body size cap and endpoint-specific throttles | Host-level DDoS mitigation/WAF is outside PHP |

This table is a scoped threat model, not a guarantee that every possible attack is blocked. A production launch still needs staging tests, server configuration review, backups and periodic dependency/runtime updates.
