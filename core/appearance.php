<?php
/**
 * Site appearance: fonts, text size and heading style chosen under
 * Admin > Settings > Appearance, plus the uploaded logo and favicon.
 *
 * An empty setting means "keep the theme's own style", so nothing changes on
 * the site until an admin picks something.
 */

/** Fonts admins can choose. 'google' is the Google Fonts family spec, or null for fonts every device has. */
function appearanceFontOptions(): array {
    return [
        'inter'       => ['label' => 'Inter',            'stack' => "'Inter', Arial, sans-serif",              'google' => 'Inter:wght@400;500;600;700;800;900'],
        'poppins'     => ['label' => 'Poppins',          'stack' => "'Poppins', Arial, sans-serif",            'google' => 'Poppins:wght@400;500;600;700;800;900'],
        'outfit'      => ['label' => 'Outfit',           'stack' => "'Outfit', Arial, sans-serif",             'google' => 'Outfit:wght@400;500;600;700;800;900'],
        'montserrat'  => ['label' => 'Montserrat',       'stack' => "'Montserrat', Arial, sans-serif",         'google' => 'Montserrat:wght@400;500;600;700;800;900'],
        'dm-sans'     => ['label' => 'DM Sans',          'stack' => "'DM Sans', Arial, sans-serif",            'google' => 'DM+Sans:wght@400;500;600;700;800;900'],
        'roboto'      => ['label' => 'Roboto',           'stack' => "'Roboto', Arial, sans-serif",             'google' => 'Roboto:wght@400;500;700;900'],
        'open-sans'   => ['label' => 'Open Sans',        'stack' => "'Open Sans', Arial, sans-serif",          'google' => 'Open+Sans:wght@400;500;600;700;800'],
        'lato'        => ['label' => 'Lato',             'stack' => "'Lato', Arial, sans-serif",               'google' => 'Lato:wght@400;700;900'],
        'nunito'      => ['label' => 'Nunito',           'stack' => "'Nunito', Arial, sans-serif",             'google' => 'Nunito:wght@400;500;600;700;800;900'],
        'raleway'     => ['label' => 'Raleway',          'stack' => "'Raleway', Arial, sans-serif",            'google' => 'Raleway:wght@400;500;600;700;800;900'],
        'work-sans'   => ['label' => 'Work Sans',        'stack' => "'Work Sans', Arial, sans-serif",          'google' => 'Work+Sans:wght@400;500;600;700;800;900'],
        'source-sans' => ['label' => 'Source Sans 3',    'stack' => "'Source Sans 3', Arial, sans-serif",      'google' => 'Source+Sans+3:wght@400;500;600;700;800;900'],
        'playfair'    => ['label' => 'Playfair Display (serif)', 'stack' => "'Playfair Display', Georgia, serif", 'google' => 'Playfair+Display:wght@400;500;600;700;800;900'],
        'merriweather'=> ['label' => 'Merriweather (serif)',     'stack' => "'Merriweather', Georgia, serif",     'google' => 'Merriweather:wght@400;700;900'],
        'lora'        => ['label' => 'Lora (serif)',             'stack' => "'Lora', Georgia, serif",             'google' => 'Lora:wght@400;500;600;700'],
        'arial'       => ['label' => 'Arial / Helvetica',        'stack' => 'Arial, Helvetica, sans-serif',       'google' => null],
        'system'      => ['label' => 'Device default (system UI)', 'stack' => "system-ui, -apple-system, 'Segoe UI', Roboto, Arial, sans-serif", 'google' => null],
        'georgia'     => ['label' => 'Georgia (serif)',          'stack' => "Georgia, 'Times New Roman', serif",  'google' => null],
    ];
}

/** Every appearance choice with its allowed values ('' = theme default). */
function appearanceChoiceOptions(): array {
    $fonts = ['' => 'Theme default'];
    foreach (appearanceFontOptions() as $key => $font) {
        $fonts[$key] = $font['label'];
    }

    $headingFonts = ['' => 'Same as body text'] + array_slice($fonts, 1, null, true);

    return [
        'font_body'      => $fonts,
        'font_heading'   => $headingFonts,
        'font_size_base' => ['' => 'Theme default (16px)', '14' => 'Small (14px)', '15' => 'Compact (15px)', '16' => 'Normal (16px)', '17' => 'Comfortable (17px)', '18' => 'Large (18px)'],
        'heading_weight' => ['' => 'Default', '400' => 'Regular', '500' => 'Medium', '600' => 'Semi-bold', '700' => 'Bold', '800' => 'Extra bold', '900' => 'Black'],
        'heading_style'  => ['' => 'Default', 'normal' => 'Upright', 'italic' => 'Italic'],
        'heading_case'   => ['' => 'Default', 'none' => 'As typed', 'uppercase' => 'UPPERCASE', 'capitalize' => 'Capitalise Each Word'],
    ];
}

/** A saved choice, or '' when it is unset or no longer allowed. */
function appearanceChoice($conn, string $key): string {
    $options = appearanceChoiceOptions()[$key] ?? [];
    $value   = trim((string)getSetting($conn, $key, ''));
    return array_key_exists($value, $options) ? $value : '';
}

/** Google Fonts stylesheet URL for the given font keys, or '' if none need loading. */
function appearanceGoogleFontsUrl(array $fontKeys): string {
    $fonts    = appearanceFontOptions();
    $families = [];
    foreach (array_unique($fontKeys) as $key) {
        if (!empty($fonts[$key]['google'])) {
            $families[] = 'family=' . $fonts[$key]['google'];
        }
    }
    return $families ? 'https://fonts.googleapis.com/css2?' . implode('&', $families) . '&display=swap' : '';
}

/**
 * <link>/<style> tags for the public site's <head>. The selectors are a little
 * more specific than the pages' own (html:root, html body) so the choice also
 * wins over styles that pages put in their body.
 */
function appearanceHeadTags($conn): string {
    $fonts   = appearanceFontOptions();
    $body    = appearanceChoice($conn, 'font_body');
    $heading = appearanceChoice($conn, 'font_heading');
    $size    = appearanceChoice($conn, 'font_size_base');
    $weight  = appearanceChoice($conn, 'heading_weight');
    $style   = appearanceChoice($conn, 'heading_style');
    $case    = appearanceChoice($conn, 'heading_case');

    $out = '';
    $url = appearanceGoogleFontsUrl(array_filter([$body, $heading]));
    if ($url !== '') {
        $out .= "  <link rel=\"preconnect\" href=\"https://fonts.googleapis.com\">\n"
              . "  <link rel=\"preconnect\" href=\"https://fonts.gstatic.com\" crossorigin>\n"
              . '  <link rel="stylesheet" href="' . htmlspecialchars($url, ENT_QUOTES) . "\">\n";
    }

    $css = [];
    if ($body !== '') {
        $stack = $fonts[$body]['stack'];
        $css[] = "html:root { --ff: {$stack}; }";
        $css[] = "html body, html body :is(button, input, select, textarea) { font-family: {$stack}; }";
    }
    if ($size !== '') {
        $css[] = 'html { font-size: ' . round((int)$size / 16 * 100, 2) . '%; }';
        $css[] = "html body { font-size: {$size}px; }";
    }

    $headingRules = [];
    if ($heading !== '') $headingRules[] = 'font-family: ' . $fonts[$heading]['stack'] . ' !important;';
    if ($weight  !== '') $headingRules[] = "font-weight: {$weight} !important;";
    if ($style   !== '') $headingRules[] = "font-style: {$style} !important;";
    if ($case    !== '') $headingRules[] = "text-transform: {$case} !important;";
    if ($headingRules) {
        $css[] = 'html body :is(h1, h2, h3, h4, h5, h6) { ' . implode(' ', $headingRules) . ' }';
    }

    if ($css) {
        $out .= "  <style id=\"site-appearance\">\n    " . implode("\n    ", $css) . "\n  </style>\n";
    }
    return $out;
}

/** <link rel="icon"> for the saved favicon (or the bundled one). $prefix as for siteLogoUrl(). */
function appearanceFaviconTag($conn, string $prefix = ''): string {
    $icon = trim((string)getSetting($conn, 'site_favicon', ''));
    if ($icon === '') {
        $icon = 'assets/img/favicon.png';
    }
    $types = ['ico' => 'image/x-icon', 'png' => 'image/png', 'svg' => 'image/svg+xml', 'gif' => 'image/gif', 'webp' => 'image/webp', 'jpg' => 'image/jpeg', 'jpeg' => 'image/jpeg'];
    $ext   = strtolower(pathinfo(parse_url($icon, PHP_URL_PATH) ?: '', PATHINFO_EXTENSION));
    $href  = preg_match('#^(https?:)?//|^/#i', $icon) ? $icon : $prefix . $icon;

    $tag = '<link rel="icon" href="' . htmlspecialchars($href, ENT_QUOTES) . '"';
    if (isset($types[$ext])) {
        $tag .= ' type="' . $types[$ext] . '"';
    }
    return $tag . '>';
}
