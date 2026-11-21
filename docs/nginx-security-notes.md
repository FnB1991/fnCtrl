# Nginx / CloudPanel security notes

Set the site document root to the project's `public/` directory only. Do not expose the project root.

The app's private files (`app/`, `lang/`, `storage/`, `config.php`, and source CSV files) must remain above the document root. Disable Varnish or any shared full-page cache for this site. Do not cache `index.php`, `login.php`, PDF endpoints, or authenticated pages.

If the CloudPanel site uses a custom Nginx include, deny dotfiles and PHP execution from any upload directory. `storage/uploads/` is outside `public/`, so it should not be directly routable.
