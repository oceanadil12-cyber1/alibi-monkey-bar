<?php
/**
 * Every page of the public website goes through here (see .htaccess and .router.php),
 * so the titles, descriptions, social tags, headings, schema, tracking codes, custom
 * code, blog and redirects published in the SEO & Marketing panel (/seo/) apply to it.
 * The work is done by seo_serve() in api/seo-site.php; when anything fails the page's
 * own file is sent as it is.
 */
require_once __DIR__ . '/seo-site.php';

seo_serve();
