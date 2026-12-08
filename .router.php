<?php
/**
 * Router for PHP's built-in dev server.
 * Handles clean URLs that Apache .htaccess would normally manage, and keeps
 * private the same files .htaccess does (this server ignores .htaccess).
 */
$uri = parse_url($_SERVER['REQUEST_URI'], PHP_URL_PATH);

// Private files. Windows ignores case, trailing dots and spaces, so compare a cleaned-up path.
$path = strtolower(rtrim(str_replace('\\', '/', rawurldecode((string) $uri)), '. '));
$path = preg_replace('#/+#', '/', $path);
if (strpos($path, ':') !== false
    || preg_match('#(^|/)\.#', $path) // dot-files and folders: .git, .env, .htaccess...
    || preg_match('#\.(md|log|bak|sql|ini|sh|zip|bat|ps1)(/|$)#', $path)
    || preg_match('#^/(docs|temp-performers|admin/inc|seo/inc|api/data|api/cache|api/vendor)(/|$)#', $path)
    || preg_match('#^/api/(config(\.example)?|site-settings|lib|db|chat-claude|chat-order|chat-log|chat-cards|chat-insights|gift-cards-lib|team-users|seo-lib|seo-site|ai-keys|composer)\.(php|json|lock)(/|$)#', $path)
    || preg_match('#^/make-site-settings\.php(/|$)#', $path)) {
    require __DIR__ . '/404.php';
    return true;
}

// Dine-in: /dine-in/table/{number}
if (preg_match('#^/dine-in/table/(\d+)/?$#', $uri, $m)) {
    $_GET['table'] = $m[1];
    require __DIR__ . '/dine-in/index.php';
    return true;
}

// Pages, the blog, sitemap.xml, robots.txt, new page addresses and redirects: through the
// SEO & Marketing panel's renderer, like the rules in .htaccess.
$seo = function (array $get) {
    $_GET = $get + $_GET;
    $_SERVER['SCRIPT_NAME'] = '/api/seo-render.php';
    $_SERVER['SCRIPT_FILENAME'] = __DIR__ . '/api/seo-render.php';
    require __DIR__ . '/api/seo-render.php';
    return true;
};
if (preg_match('#^/(sitemap\.xml|robots\.txt)$#', $uri, $m)) return $seo(['seo_special' => $m[1]]);
if (preg_match('#^/blog/?$#', $uri)) return $seo(['seo_blog' => '']);
if (preg_match('#^/blog/([a-z0-9-]+)/?$#', $uri, $m)) return $seo(['seo_blog' => $m[1]]);
if ($uri === '/' || $uri === '') return $seo(['seo_page' => 'index.html']);
if (preg_match('#^/([a-z0-9-]+\.html)$#', $uri, $m) && is_file(__DIR__ . '/' . $m[1])) return $seo(['seo_page' => $m[1]]);
if (preg_match('#^/([a-z0-9-]+)/?$#', $uri, $m) && is_file(__DIR__ . '/' . $m[1] . '.html') && !is_dir(__DIR__ . '/' . $m[1])) return $seo(['seo_page' => $m[1] . '.html']);
if ($uri !== '/' && !file_exists(__DIR__ . $uri)) return $seo(['seo_path' => '1']);

// Let PHP's built-in server handle static files and existing PHP scripts
return false;
