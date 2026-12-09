<?php
/**
 * Images: the library of blog pictures (uploads and every picture a post uses, with the
 * posts that use it), then the site's own photos. Uploads go to images/blog/{year}/ (made
 * smaller and WebP when the server can). In a blog post, "Choose from library" reuses them.
 * The Software Team and admins may delete an upload.
 */
if (!defined('SEO_PANEL')) { http_response_code(403); exit('Forbidden'); }

require_once __DIR__ . '/../api.php';

function seo_page_media(): void
{
    if (is_post()) {
        require_csrf();
        $file = (string) ($_POST['delete'] ?? '');
        if (!seo_can('technical')) { flash('Only the Software Team or an admin can delete images.', 'err'); redirect(admin_url('media')); }
        $real = realpath(SEO_SITE_DIR . '/' . $file);
        $dir = realpath(SEO_SITE_DIR . '/' . SEO_UPLOAD_DIR);
        if ($real && $dir && strpos($real, $dir . DIRECTORY_SEPARATOR) === 0 && is_file($real) && preg_match('/\.(webp|jpe?g|png|gif)$/i', $real)) {
            @unlink($real);
            admin_log('seo.delete', 'image ' . $file);
            flash('Image deleted. Pages and posts that used it will show no picture there.');
        } else {
            flash('Only uploaded images can be deleted here.', 'err');
        }
        redirect(admin_url('media'));
    }
    $list = seo_media_list();
    $grids = ['blog' => '', 'site' => ''];
    $counts = ['blog' => 0, 'site' => 0];
    foreach ($list as $img) {
        $k = $img['group'] === 'Blog images' ? 'blog' : 'site';
        $counts[$k]++;
        $posts = $img['posts'] ?? [];
        $used = $posts ? 'In ' . (count($posts) === 1 ? 'the post' : count($posts) . ' posts') . ': ' . implode(', ', $posts) : ($k === 'blog' ? 'Not in a post yet' : $img['group']);
        $grids[$k] .= '<figure class="seo-tile"><a href="' . h($img['src']) . '" target="_blank" rel="noopener"><img loading="lazy" src="' . h($img['src']) . '" alt=""></a>'
            . '<figcaption><span class="small" title="' . h($img['url']) . '">' . h($img['name']) . '</span><span class="muted small seo-tile-use" title="' . h($used) . '">' . h($used) . '</span>'
            . '<span class="btns"><button type="button" class="btn-tiny" data-copy="' . h($img['url']) . '" title="Copy the address">Copy</button>'
            . (!empty($img['upload']) && seo_can('technical') ? form_open(admin_url('media'), 'inline') . '<button class="btn-tiny danger" name="delete" value="' . h($img['url']) . '" data-confirm="' . h('Delete this image for good?' . ($posts ? ' ' . implode(', ', $posts) . ' will lose the picture.' : '')) . '">Delete</button></form>' : '')
            . '</span></figcaption></figure>';
    }
    $section = fn(string $title, int $n, string $note, string $grid) => '<section class="seo-lib" data-tiles>'
        . '<div class="seo-lib-head"><h2>' . h($title) . ' <span class="muted">' . $n . '</span></h2><p class="muted small">' . $note . '</p></div>'
        . '<div class="seo-tiles">' . $grid . '</div></section>';
    $body = page_head('Images', 'Every picture used in a blog post, and the site\'s own photos. Big photos are made smaller automatically when the server can.',
            '<label class="btn primary">' . icon('download', 16) . '<span>Upload images</span><input type="file" accept="image/jpeg,image/png,image/webp,image/gif" multiple data-upload-page hidden></label>')
        . '<div class="callout">' . icon('info', 16) . '<span>Tips: landscape pictures at least 1200 px wide for posts; 1200 × 630 for social sharing. Name files with words (<code>drag-brunch-stage.jpg</code>), not <code>IMG_2045.jpg</code>: the name becomes part of the address.</span></div>'
        . '<input type="search" class="seo-media-search page" placeholder="Search images or posts" data-tile-search>'
        . ($grids['blog'] !== ''
            ? $section('Blog images', $counts['blog'], 'Pictures uploaded here or in a post, and every picture a blog post uses. To reuse one, open a post and click <b>Choose from library</b> under any image.', $grids['blog'])
            : empty_state('No blog images yet', 'Pictures you upload, here or in a blog post, are kept here to reuse in other posts.', 'download'))
        . ($grids['site'] !== '' ? $section('Site photos', $counts['site'], 'The website\'s own photos and event posters. Copy an address to use one.', $grids['site']) : '');
    seo_render('Images', $body, 'media');
}
