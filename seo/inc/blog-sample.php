<?php
/**
 * The blog template's example posts: what a finished post looks like once it is live.
 * Shown by ?preview=blog-sample (one post) and ?preview=blog-sample-list (the blog page),
 * framed by Blog posts → Blog template. "Start a post from this template" copies the
 * first one into a new draft, so the team only has to change the words and pictures.
 * Nothing here is ever saved or published by itself.
 */
if (!defined('SEO_PANEL')) { http_response_code(403); exit('Forbidden'); }

/** Item key => post data, newest first. The first is the full example. */
function seo_blog_samples(): array
{
    $today = date('Y-m-d');
    $full = [
        'title' => 'Your Guide to Sunday Drag Brunch in Wilton Manors',
        'slug' => 'sunday-drag-brunch-wilton-manors',
        'h1' => 'Your Guide to *Sunday Drag Brunch*',
        'excerpt' => 'Everything to know before your first Sunday Brunch & Drag at The Alibi: when to arrive, what to order, and how to get the best seat for the show.',
        'meta_title' => 'Sunday Drag Brunch in Wilton Manors | Alibi Monkey Bar',
        'meta_description' => 'Planning a Sunday drag brunch in Wilton Manors? Here is what to expect at The Alibi: the show, the food, the drinks and how to book a table.',
        'featured_image' => 'images/site/drag-performer-portrait-1600.webp',
        'image_alt' => 'Drag performer in a sparkling gown on stage at Alibi Monkey Bar',
        'author' => 'The Alibi Team',
        'published_date' => $today,
        'category' => 'Events',
        'tags' => 'drag brunch, sunday brunch, wilton manors, drag show',
        'toc' => true,
        'intro' => "Sunday drag brunch at **Georgie's Alibi Monkey Bar** is one of the best ways to end the weekend in Wilton Manors: great food, bottomless energy and a show you'll be talking about all week.\n\nThis is an example post. It shows every part a blog post can have, so you can see how yours will look once it's live.",
        'blocks' => [
            ['type' => 'h2', 'text' => 'What to Expect at Drag Brunch'],
            ['type' => 'text', 'text' => "Brunch starts with food from our scratch kitchen and drinks from the bar. Then the lights go down and the queens take over: comedy, lip-syncs, dance numbers and plenty of audience moments.\n\nCheck the [events page](events.html) for this week's line-up."],
            ['type' => 'image', 'src' => 'images/site/entertainment-stage-scene-1600.webp', 'alt' => 'The stage at Alibi Monkey Bar during a show', 'caption' => 'A picture inside the post, with its caption underneath.', 'link' => ''],
            ['type' => 'h3', 'text' => 'Food and Drinks'],
            ['type' => 'text', 'text' => 'Order from the full menu or keep it simple with brunch favorites. Ask your server about the cocktail specials of the day.'],
            ['type' => 'list', 'items' => "Arrive 20 minutes early for the best seats\nBring cash to tip the performers\nBook ahead for groups of six or more\nCelebrating? Tell us when you book", 'ordered' => false],
            ['type' => 'h3', 'text' => 'Where to Sit'],
            ['type' => 'text', 'text' => 'Tables near the stage are closest to the action (and the most likely to be pulled into the show). Prefer to watch from a distance? Ask for a table further back or a seat at the bar.'],
            ['type' => 'quote', 'text' => 'The best Sunday in Wilton Manors. We laughed the whole way through.', 'cite' => 'A happy guest'],
            ['type' => 'h2', 'text' => 'How to Book Your Table'],
            ['type' => 'text', 'text' => 'Sunday brunch fills up fast, so booking ahead is the easiest way to get a good table. Call us or send a message from the contact page.'],
            ['type' => 'cta', 'text' => 'Ready for Sunday?', 'label' => 'Book a table', 'url' => 'contact.html'],
        ],
        'faq' => [
            ['q' => 'Do I need a reservation for drag brunch?', 'a' => "It isn't required, but Sundays get busy. Booking ahead is the best way to get a table near the stage."],
            ['q' => 'Is drag brunch family friendly?', 'a' => 'Shows are made for adults. Ask our team when you book if you are unsure.'],
            ['q' => 'Where is Alibi Monkey Bar?', 'a' => 'At 2266 Wilton Drive in Wilton Manors, Florida.'],
        ],
        'references' => [
            ['title' => 'Example of a source you quoted (opens in a new tab)', 'url' => 'https://example.com/', 'nofollow' => true],
        ],
        'related' => ['sample2', 'sample3'],
        'cta_on' => true,
    ];
    $short = fn(string $title, string $slug, string $excerpt, string $img, string $cat, int $daysAgo) => [
        'title' => $title, 'slug' => $slug, 'excerpt' => $excerpt, 'featured_image' => $img, 'image_alt' => $title,
        'category' => $cat, 'author' => 'The Alibi Team', 'published_date' => date('Y-m-d', strtotime("-$daysAgo days")),
        'intro' => $excerpt, 'blocks' => [['type' => 'text', 'text' => $excerpt]], 'cta_on' => true,
    ];
    return [
        'sample' => $full,
        'sample2' => $short('Five Cocktails to Try This Month', 'five-cocktails-to-try',
            'An example of a second post: a short list of drinks from the bar, shown here as a card on the blog page.',
            'images/site/cocktail-photo-1024.webp', 'Food & Drinks', 6),
        'sample3' => $short('A Night on the Patio', 'a-night-on-the-patio',
            'An example of a third post. The newest posts come first, and each card links to the full post.',
            'images/site/outdoor-patio-scene-1024.webp', 'News', 13),
    ];
}

/** The parts of a post, in order, and which field of the editor fills each one. */
function seo_blog_template_parts(): array
{
    return [
        ['Banner', 'Category, the H1 heading (a <code>*word*</code> in gold), author, date and reading time.', 'Post details'],
        ['Featured image', 'The big picture at the top. Also used on the blog page card and when the post is shared.', 'Featured image'],
        ['Introduction', 'The opening paragraphs.', 'Content → Introduction'],
        ['Table of contents', 'Made for you from the H2 and H3 headings.', 'Content → Table of contents'],
        ['Sections', 'H2 and H3 headings, text, pictures with captions, lists, quotes, YouTube videos and buttons, in any order.', 'Content → Add a section'],
        ['Tags and share links', 'Tags under the post, then Facebook, X, LinkedIn, WhatsApp and email buttons.', 'Post details → Tags'],
        ['FAQs', 'Questions that open when tapped. Google can show them in search results too.', 'FAQs'],
        ['References', 'The sources you quoted.', 'External references'],
        ['Related posts', 'Three cards linking to other posts.', 'Related posts'],
        ['Call to action', 'The gold box at the end with a button.', 'Call to action'],
    ];
}
