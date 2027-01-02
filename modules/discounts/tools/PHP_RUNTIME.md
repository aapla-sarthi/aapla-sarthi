# Discount module PHP runtime

The module requires 64-bit PHP 8.2 or newer and PDO MySQL. Apache and the PHP CLI can use different runtimes, so check the browser response as well as the command line.

With XAMPP Apache running, open:

`http://localhost/aapla-sarthi/modules/discounts/tools/php_runtime_check.php`

The response should show `"compatible": true` and all three checks as `true`. The `sapi` field identifies the PHP handler serving the request. The check accepts requests from the local machine only and does not connect to the database.

For a separate CLI check from the repository root:

```powershell
C:\xampp\php\php.exe modules\discounts\tools\php_runtime_check.php
```

If the browser reports an older PHP version, check the active Apache configuration and restart Apache after correcting the PHP installation. For the standard XAMPP layout, `C:\xampp\apache\conf\extra\httpd-xampp.conf` loads the matching thread-safe PHP module and points `PHPIniDir` at `C:/xampp/php`. Use a compatible XAMPP/PHP distribution with matching Apache and PHP binaries. Enable `pdo_mysql` in the PHP configuration used by Apache, then repeat the browser check.
