# 🐵 MonkeysLegion Session Manager Usage

Welcome! This guide will help you manage user sessions in your application.

## 1. What is a Session?
A **Session** is a way to remember a user across multiple page visits.
-   **Standard Data**: Stored until you delete it or the session expires (e.g., User ID, Theme).
-   **Flash Data**: Stored **only for the next request** (e.g., "Success!" message after a form submit).

---

## 2. Setup (The Factory Way)

Use the `DriverFactory` to create the storage driver easily.

```php
use MonkeysLegion\Session\Factory\DriverFactory;
use MonkeysLegion\Session\SessionManager;

// 1. Create the Driver (where to store data)
$factory = new DriverFactory();
$driver = $factory->make('file', [
    'path' => __DIR__ . '/storage/sessions',
    'lifetime' => 3600 // 1 hour
]);

// 2. Create the Manager
$session = new SessionManager($driver);
```

---

## 3. Configuration & Installation

### Publishing Config
You can publish the default configuration file to your project's `config` directory using the following CLI command:

```bash
php ml session:publish
```
This will create `config/session.php` where you can customize drivers, lifetimes, and cookie settings.

---

## 4. Basic Usage

### Starting
You must start the session before using it.
```php
$session->start();
```

Session IDs must be exactly 40 lowercase hexadecimal characters. A missing, malformed, or unknown session cookie starts a fresh session with a server-generated ID.

### Storing & Retrieving Data
Values stored here stick around until the session expires. With the default native serializer, store scalars and arrays rather than object instances: previously stored class instances are not restored as their original classes.

```php
// Save data
$session->set('username', 'HanSolo');
$session->set('role', 'pilot');

// Get data (second argument is default if missing)
$user = $session->get('username', 'Guest'); 

// Check if exists
if ($session->has('role')) {
    // ...
}

// Delete data
$session->forget('role');
```

---

## 4. Flash Data (Temporary Messages)

**Flash Data** is special. It is saved now but is meant to be shown **on the next page load** (like after a redirect). After that, it disappears automatically.

```php
// Page 1: processing_form.php
$session->flash('message', 'Profile updated!');
// Redirect to Page 2...

// Page 2: profile.php
echo $session->getFlash('message'); // Outputs: "Profile updated!"
// If you refresh Page 2 again, it will be null (gone).
```

-   `flash($key, $value)`: Set message for next request.
-   `getFlash($key)`: Get message.
-   `reflash()`: Keep all flash data for *one more* request.

---

## 5. Security & Metadata

### Metadata (Who is this?)
Session middleware records the User Agent and uses the `client_ip` request attribute when it contains a valid IP address. Otherwise it uses a valid `REMOTE_ADDR`, if available. Behind a proxy, run trusted-proxy middleware before session middleware to set `client_ip`; session middleware does not read forwarding headers directly.
```php
$session->setUserId(42); // Link session to User #42
$session->save(); // Persist changes
```

### Regenerating ID (Important!)
To prevent **Session Fixation** attacks, you should change the Session ID when a user logs in or out.

**Create a new ID, keep the data:**
```php
$session->regenerate(); 
// The ID is now different, but 'username' is still 'HanSolo'.
// Make sure to call save() AFTER regenerating!
$session->save(); 
```

---

## 7. CSRF Protection

The session manager includes built-in CSRF (Cross-Site Request Forgery) protection.

### The Token
A unique token is automatically generated when a session starts.

```php
// Get the current CSRF token
$token = $session->token();

// Regenerate the token (useful after login)
$session->regenerateToken();
```

### Protection Middleware
Add `VerifyCsrfToken` after `SessionMiddleware` in your PSR-15 pipeline. It delegates validation to the HTTP package's `SessionCsrfMiddleware` using the active session; the verifier does not start a session itself.

```php
use MonkeysLegion\Session\Middleware\VerifyCsrfToken;

// In your middleware stack (after SessionMiddleware)
$csrfMiddleware = new VerifyCsrfToken($sessionManager, origin: 'https://app.example.com');
```

`GET`, `HEAD`, and `OPTIONS` do not require a token. For all other methods, the first present token source is authoritative: `X-CSRF-TOKEN`, then `X-XSRF-TOKEN`, then the `_csrf` field in the parsed body. When an `Origin` header is present, it must match the configured application origin (scheme, host, and port if non-default, without a trailing slash). Supply a trusted configuration value, not a value derived from the request. Without a configured origin, requests that require validation and send `Origin` are rejected. Requests marked cross-site by `Sec-Fetch-Site` are also rejected.

Validation failures return a `419 application/problem+json` response instead of throwing. Non-exempt responses carry `Cache-Control: private, no-store`.

Subclasses can still override the protected `$except` array. Entries without a trailing slash match an exact path (for example, `/webhook`); entries ending in `/` match a subtree (for example, `/api/`). Validation and request token extraction are now owned by HTTP. The old protected helpers (`shouldSkip()`, `isReading()`, `tokensMatch()`, and `getTokenFromRequest()`) are no longer called. If you overrode them, migrate to the HTTP middleware's configuration or register your own middleware.

---

## 8. Middleware Integration (PSR-15)

To use sessions in a PSR-15 compatible framework, you should add the `SessionMiddleware` to your global middleware stack.

```php
use MonkeysLegion\Session\Middleware\SessionMiddleware;

$config = include 'config/session.php';
$middleware = new SessionMiddleware($sessionManager, $config);
```

Session middleware uses the HTTP package's validated cookie writer. Configure `cookie_samesite` as `Lax`, `Strict`, or `None` (case-insensitive); `None` requires `cookie_secure: true`. For an HTTPS-only host-scoped session, pass a name such as `__Host-ml_session` to `SessionManager`, keep `cookie_path` at `/`, and leave `cookie_domain` empty. Invalid cookie options fail during middleware construction.

### Recommended Order:
1. `SessionMiddleware` (Starts the session)
2. `VerifyCsrfToken` (Protects against CSRF)
3. Your Application Logic

---

## 9. The Complete Flow

Here is how a typical request looks:

```php
// 1. Start
$session->start();

// 2. Logic
$session->set('visited', true);

if ($loginSuccess) {
    $session->regenerate(); // New ID for security
    $session->setUserId($user->id);
}

// 3. Save & Close
// This writes data to the file/db and releases the lock.
$session->save(); 
```

---

## 10. Session Encryption

The library supports AES-256-GCM encryption for session payloads to protect sensitive user data.

### Configuration

Enable encryption and define your key ring in `config/session.php`. The key ring supports multiple keys for smooth rotation.

```php
'encrypt' => true,

'keys' => [
    'v2' => 'your-32-character-current-key',
    'v1' => 'your-32-character-old-key',
],
```

- **Encryption**: Always uses the first key in the `keys` array.
- **Decryption**: Attempts all keys in the `keys` array (starting with the one identified in the payload), allowing old sessions to remain valid after a key rotation.
- **Automatic Migration**: When a session is decrypted using an old key, it is automatically re-encrypted with the current key when saved.
- **Fail-Safe**: If decryption fails (e.g., due to key loss or tampering), the session is silently cleared, and the user is treated as having a new, empty session.

### Manual Setup (Advanced)

If you are not using the provided middleware, you can inject an `EncryptedSerializer` manually:

```php
use MonkeysLegion\Session\NativeSerializer;
use MonkeysLegion\Session\EncryptedSerializer;

$native = new NativeSerializer();
$encrypter = new EncryptedSerializer($native, [
    'v1' => $appKey
]);

$session = new SessionManager($driver, $encrypter);
```
