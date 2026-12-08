<?php
/** How to use: a short guide for the Marketing team. */
if (!defined('SEO_PANEL')) { http_response_code(403); exit('Forbidden'); }

function seo_page_help(): void
{
    $steps = [
        ['Draft → Preview → Publish', 'Every change is first saved as a <b>draft</b>: the website doesn\'t change. <b>Preview</b> opens the page as it will look (even before you save). <b>Publish</b> puts it live. <b>Discard draft changes</b> goes back to what is live.'],
        ['Page SEO', 'Pages &amp; SEO → pick a page. Set the <b>meta title</b> (30–60 characters) and <b>meta description</b> (70–160): the counters turn green when the length is right, and the Google preview shows how it will look. Blank fields keep what the page already has.'],
        ['URL slug', 'Changing a page\'s slug gives it a new address. The old address redirects to the new one automatically and every link on the site is updated. Do it rarely: Google takes a few days to catch up.'],
        ['Headings', 'Each page lists all its headings top to bottom. Change a heading\'s level (H1–H6) or its words. Rules: <b>one H1 per page</b>, H2 for sections, H3 inside an H2. Write <code>*word*</code> to show a word in gold, like the rest of the site.'],
        ['Blog', 'Blog posts → Write a new post. Fill in the title (the slug fills itself), featured image with alt text, introduction, then add sections: H2 heading, text, images, lists… Add FAQs, references and related posts, check the SEO box, preview, publish. A future published date schedules the post.'],
        ['Links inside posts', 'Click into a text box, then pick a page in <b>Insert a link</b>. Or write <code>[words](menu.html)</code>. Link to other posts and pages of the site: it helps SEO.'],
        ['Tracking codes', 'Tracking &amp; analytics: paste the ID (or the whole code; the ID is picked out) for GA4, Tag Manager, Search Console, Meta, TikTok or LinkedIn, then publish. Previews never count as visits.'],
        ['Custom code', 'For anything else (Google Ads conversions, chat widgets, other verification tags): Custom code → Add a snippet. Choose where it goes (head, body start, footer, body end) and on which pages. The Software Team reviews and publishes it.'],
        ['Schema', 'Schema holds the business details Google shows (address, phone, hours, social profiles). Pages can add FAQs; posts get article schema automatically.'],
        ['Undo anything', 'Every version is kept. Open an item\'s <b>Change history</b> tab (or System → Change history), preview an old version and <b>Restore</b> it, then publish.'],
        ['Warnings', 'The <b>Checks</b> box lists problems: red errors (fix these), yellow warnings, blue tips. Only a broken address, canonical or schema stops publishing.'],
    ];
    $out = '<div class="seo-guide">';
    foreach ($steps as $i => [$t, $d]) $out .= '<div class="seo-step"><span class="seo-step-n">' . ($i + 1) . '</span><div><h3>' . h($t) . '</h3><p>' . $d . '</p></div></div>';
    $out .= '</div>';
    $roles = '<ul class="seo-mini"><li><b>Marketing</b>: everything in this panel; custom code is saved as a draft for the Software Team to publish.</li>'
        . '<li><b>Software Team</b>: everything, plus Settings (site address, redirects, robots.txt, safe mode) and publishing code.</li>'
        . '<li><b>Admin</b>: everything, plus deciding whether Marketing may publish code. Accounts are made in the admin panel → Team accounts.</li></ul>';
    seo_render('How to use', page_head('How to use this panel', 'A quick guide for the Marketing team.') . card('The basics', $out) . card('Who can do what', $roles), 'help');
}
