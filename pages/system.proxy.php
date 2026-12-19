<?php

/**
 * System › Proxy (admins): registered sources with their addresses, rules and cache; clean up and delete the cache,
 * check which source allows a URL. The cronjob proxy_cleanup and the console commands proxy:* do the same.
 */

use Klxm\Proxy\Fetcher;
use Klxm\Proxy\Format;
use Klxm\Proxy\Proxy;
use Klxm\Proxy\Source;
use Klxm\Proxy\Sources;
use Klxm\Proxy\Storage;
use Klxm\Proxy\Store;
use Redaxo\Core\Filesystem\Url;
use Redaxo\Core\Http\Request;
use Redaxo\Core\Security\CsrfToken;
use Redaxo\Core\Translation\I18n;
use Redaxo\Core\Translation\Translatable;
use Redaxo\Core\View\Component\Button;
use Redaxo\Core\View\Component\ButtonSize;
use Redaxo\Core\View\Component\ButtonVariant;
use Redaxo\Core\View\Component\IconName;
use Redaxo\Core\View\Component\Section;
use Redaxo\Core\View\Component\Table;
use Redaxo\Core\View\Component\TableColumn;
use Redaxo\Core\View\Component\TableColumnType;
use Redaxo\Core\View\Html;
use Redaxo\Core\View\Message;

use function Redaxo\Core\View\escape;

$csrf = CsrfToken::factory('proxy');
$func = Request::post('func', 'string', '');
$name = Request::post('source', 'string', '');
$checkUrl = trim(Request::post('check_url', 'string', ''));
$sources = Sources::all();

/** POST form with token, action and optional source; $inner is HTML */
$form = static function (string $func, string $inner, string $source = '') use ($csrf): string {
    return '<form method="post" action="' . escape(Url::currentBackendPage()) . '">' . $csrf->getHiddenField()
        . '<input type="hidden" name="func" value="' . escape($func) . '">'
        . ('' !== $source ? '<input type="hidden" name="source" value="' . escape($source) . '">' : '') . $inner . '</form>';
};

if ('' !== $func && !$csrf->isValid()) {
    echo Message::error(I18n::msg('csrf_token_invalid'));
    $func = '';
}
if ('' !== $func && '' !== $name && !isset($sources[$name])) {
    $func = '';
}
switch ($func) {
    case 'clean':
        session_write_close();
        $d = Proxy::clean('' !== $name ? $name : null);
        echo Message::success(I18n::msg('proxy_cleaned', (string) $d['files'], Format::bytes($d['bytes'])));
        break;

    case 'clear':
        session_write_close();
        echo Proxy::clear('' !== $name ? $name : null) ? Message::success(I18n::msg('proxy_cleared')) : Message::error(I18n::msg('proxy_clear_error'));
        break;
}

foreach (Sources::errors() as $error) {
    echo Message::error(escape($error));
}

// ---------- sources ----------
$rows = [];
foreach ($sources as $source) {
    $rows[] = ['source' => $source, 'stats' => Store::stats($source)];
}
$na = '–';
$table = new Table([
    new TableColumn(new Translatable('proxy_source'), static fn (array $r): Html => Html::raw(
        '<strong>' . escape($r['source']->label) . '</strong> <code>' . escape($r['source']->name) . '</code>'
        . ('' !== $r['source']->description ? '<br><small>' . escape($r['source']->description) . '</small>' : ''),
    )),
    new TableColumn(new Translatable('proxy_access'), static fn (array $r): string => I18n::rawMsg($r['source']->public ? 'proxy_access_public' : 'proxy_access_server')),
    new TableColumn(new Translatable('proxy_storage'), static fn (array $r): string => I18n::rawMsg(Storage::Data === $r['source']->storage ? 'proxy_storage_data' : 'proxy_storage_cache')),
    new TableColumn(new Translatable('proxy_ttl'), static fn (array $r): string => is_int($r['source']->ttl) ? Format::seconds($r['source']->ttl) : I18n::rawMsg('proxy_ttl_per_url')),
    new TableColumn(new Translatable('proxy_limits'), static fn (array $r): Html => Html::raw(
        '<small>' . I18n::msg('proxy_limit_size', $r['source']->maxSize > 0 ? $r['source']->maxSize . ' MB' : I18n::rawMsg('proxy_unlimited')) . '<br>'
        . I18n::msg('proxy_limit_age', (string) $r['source']->maxAge) . '<br>'
        . I18n::msg('proxy_limit_file', Format::bytes($r['source']->maxBytes)) . '</small>',
    )),
    new TableColumn(new Translatable('proxy_files'), static fn (array $r): string => number_format($r['stats']['files'], 0, ',', '.'), TableColumnType::Number),
    new TableColumn(new Translatable('proxy_size'), static fn (array $r): string => Format::bytes($r['stats']['bytes']), TableColumnType::Number),
    new TableColumn(new Translatable('proxy_oldest'), static fn (array $r): string => null === $r['stats']['oldest'] ? $na : date('d.m.Y H:i', $r['stats']['oldest'])),
    new TableColumn(new Translatable('proxy_actions'), static fn (array $r): Html => Html::raw('<div class="rex-button-toolbar">'
        . $form('clean', (string) new Button(new Translatable('proxy_clean'), icon: IconName::Clear, size: ButtonSize::Small, type: 'submit')->render(), $r['source']->name)
        . ' ' . $form('clear', (string) new Button(new Translatable('proxy_clear'), icon: IconName::Delete, variant: ButtonVariant::Danger, size: ButtonSize::Small,
            confirm: I18n::rawMsg('proxy_clear_confirm', $r['source']->label), type: 'submit')->render(), $r['source']->name)
        . '</div>',
    ), TableColumnType::Action),
], $rows, empty: new Translatable('proxy_no_sources'));

$buttons = '<div class="rex-button-toolbar">' . $form('clean', (string) new Button(new Translatable('proxy_clean_all'), icon: IconName::Clear, type: 'submit')->render())
    . ' ' . $form('clear', (string) new Button(new Translatable('proxy_clear_all'), icon: IconName::Delete, variant: ButtonVariant::Danger,
        confirm: I18n::rawMsg('proxy_clear_all_confirm'), type: 'submit')->render()) . '</div>';

echo new Section(
    title: new Translatable('proxy_sources'),
    body: Html::raw('<p>' . I18n::msg('proxy_intro') . '</p>'),
    content: $table,
    footer: Html::raw($buttons),
)->render();

// ---------- paused hosts ----------
$paused = Fetcher::pausedHosts();
if ([] !== $paused) {
    echo Message::warning(I18n::msg('proxy_paused', implode(', ', $paused), (string) Fetcher::PAUSE));
}

// ---------- check a URL ----------
$result = '';
if ('check' === $func && '' !== $checkUrl) {
    $normalized = Proxy::normalizeUrl($checkUrl);
    $matches = array_filter($sources, static fn (Source $s): bool => $s->allows($normalized));
    if ([] === $matches) {
        $result = Message::warning(I18n::msg('proxy_check_none'));
    } else {
        $list = '';
        foreach ($matches as $s) {
            $list .= '<li><strong>' . escape($s->label) . '</strong> <code>' . escape($s->name) . '</code> – '
                . I18n::msg($s->public ? 'proxy_access_public' : 'proxy_access_server')
                . ($s->public ? '<br><small><code>' . escape(Proxy::url($s->name, $normalized)) . '</code></small>' : '') . '</li>';
        }
        $result = Message::success(I18n::msg('proxy_check_allowed') . '<ul>' . $list . '</ul>');
    }
}
$check = $form('check',
    '<div class="rex-field"><div class="rex-field-label"><label for="proxy-check-url">' . I18n::msg('proxy_check_url') . '</label></div>'
    . '<div class="rex-field-control"><input class="rex-input" type="url" id="proxy-check-url" name="check_url" value="' . escape($checkUrl) . '" placeholder="https://" spellcheck="false" autocomplete="off">'
    . '<p class="rex-field-note">' . I18n::msg('proxy_check_notice') . '</p></div></div>'
    . (string) new Button(new Translatable('proxy_check'), icon: IconName::Search, type: 'submit')->render());
echo new Section(title: new Translatable('proxy_check_title'), body: Html::raw($result . $check))->render();

// ---------- allowed addresses ----------
$list = '';
foreach ($sources as $source) {
    $items = '';
    foreach ($source->prefixes as $prefix) {
        $items .= '<li><code>' . escape($prefix) . '</code></li>';
    }
    $list .= '<h3>' . escape($source->label) . ' <code>' . escape($source->name) . '</code></h3>'
        . ('' !== $items ? '<ul>' . $items . '</ul>' : '<p>' . I18n::msg('proxy_no_prefixes') . '</p>')
        . '<p><small>' . I18n::msg('proxy_types') . ': ' . escape(implode(', ', $source->types)) . '</small></p>';
}
echo new Section(
    title: new Translatable('proxy_prefixes'),
    body: Html::raw('<p>' . I18n::msg('proxy_prefixes_intro') . '</p>' . $list),
    collapsible: true,
    collapsed: true,
)->render();
