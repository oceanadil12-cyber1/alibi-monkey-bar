<?php
/**
 * Images: upload pictures for blog posts and social sharing, and copy their address.
 * Uploads go to images/blog/{year}/ (made smaller and WebP when the server can).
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
    $grid = '';
    foreach ($list as $img) {
        $grid .= '<figure class="seo-tile"><a href="' . h($img['src']) . '" target="_blank" rel="noopener"><img loading="lazy" src="' . h($img['src']) . '" alt=""></a>'
            . '<figcaption><span class="small" title="' . h($img['url']) . '">' . h($img['name']) . '</span><span class="muted small">' . h($img['group']) . '</span>'
            . '<span class="btns"><button type="button" class="btn-tiny" data-copy="' . h($img['url']) . '" title="Copy the address">Copy</button>'
            . ($img['group'] === 'Uploads' && seo_can('technical') ? form_open(admin_url('media'), 'inline') . '<button class="btn-tiny danger" name="delete" value="' . h($img['url']) . '" data-confirm="Delete this image for good? Posts using it will lose the picture.">Delete</button></form>' : '')
            . '</span></figcaption></figure>';
    }
    $body = page_head('Images', 'Upload pictures for posts and social sharing. Big photos are made smaller automatically when the server can.',
            '<label class="btn primary">' . icon('download', 16) . '<span>Upload images</span><input type="file" accept="image/jpeg,image/png,image/webp,image/gif" multiple data-upload-page hidden></label>')
        . '<div class="callout">' . icon('info', 16) . '<span>Tips: landscape pictures at least 1200 px wide for posts; 1200 × 630 for social sharing. Name files with words (<code>drag-brunch-stage.jpg</code>), not <code>IMG_2045.jpg</code>: the name becomes part of the address.</span></div>'
        . '<input type="search" class="seo-media-search page" placeholder="Search images" data-tile-search>'
        . ($grid !== '' ? '<div class="seo-tiles" data-tiles>' . $grid . '</div>' : empty_state('No images yet', 'Upload the first one with the button above.', 'download'));
    seo_render('Images', $body, 'media');
}
