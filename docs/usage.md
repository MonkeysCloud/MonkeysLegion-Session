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
To protect your routes, add the `VerifyCsrfToken` middleware to your PSR-15 pipeline. It will automatically check POST, PUT, PATCH, and DELETE requests for a valid token.

```php
use MonkeysLegion\Session\Middleware\VerifyCsrfToken;

// In your middleware stack (after SessionMiddleware)
$csrfMiddleware = new VerifyCsrfToken($sessionManager);
```

The middleware protects your application by performing the following checks:
1.  **Method Check:** It completely ignores read-only HTTP methods (`GET`, `HEAD`, `OPTIONS`).
2.  **Token Extraction:** For state-changing methods (`POST`, `PUT`, `PATCH`, `DELETE`), it attempts to find the provided token in:
    *   The `_csrf` field in the request body (e.g., standard HTML forms).
    *   The `X-CSRF-TOKEN` HTTP header (common for standard AJAX requests).
    *   The `X-XSRF-TOKEN` HTTP header (common for Axios/Angular setups).
3.  **Verification:** It compares the provided token against the one stored securely in the user's `SessionManager` using a constant-time string comparison (`hash_equals`) to prevent timing attacks. If they do not match, a `RuntimeException` is thrown.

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
