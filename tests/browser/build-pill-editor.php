<?php
if ( 'cli' !== PHP_SAPI ) { exit; } // Tests run from the command line only; over the web they do nothing (1.226.5).
/*
 * Two report sections with the real admin script and WordPress's own text
 * editor (Karl, 1.224.1: "why does it say not saved yet when its published").
 * One has a text editor with saved words in it, one has only a box.
 */
$wp = realpath(dirname(__DIR__, 5) . '/wp-includes/js/tinymce');
if (!$wp) { fwrite(STDERR, "WordPress's tinymce not found\n"); exit(1); }
$base = 'file:///' . ltrim(str_replace('\\', '/', $wp), '/');
$sec = function ($id, $inner) {
  return '<div class="bftd-section" id="bftd-' . $id . '"><div class="bftd-section-head"><span class="bftd-section-meta"><span class="bftd-pill bftd-pill-good">Shown to the family</span></span></div>' . $inner . '</div>';
};
$html = '<!doctype html><html><head><meta charset="utf-8">'
  . '<script>' . file_get_contents(__DIR__ . '/jquery.js') . '</script>'
  . '<script>window.BFTD = { ajax_url: "/ajax", nonce: "n" }; jQuery.fn.sortable = function () { return this; };</script>'
  . '<script src="' . $base . '/tinymce.min.js"></script>'
  . '</head><body class="wp-admin wp-core-ui"><div class="bftd-box">'
  . $sec('overview', '<textarea id="ed1"><p>The saved overview.</p></textarea>')
  . $sec('other', '<input type="text" id="box1" value="kept">')
  . '</div><script>' . file_get_contents(dirname(dirname(__DIR__)) . '/assets/js/bftd-admin.js') . '</script>'
  . '<script>tinymce.baseURL = ' . json_encode($base) . '; tinymce.suffix = ".min"; tinymce.init({ selector: "#ed1", menubar: false, plugins: "", toolbar: "bold" });</script>'
  . '</body></html>';
file_put_contents(__DIR__ . '/pill-editor.html', $html);
echo __DIR__ . '/pill-editor.html' . "\n";
