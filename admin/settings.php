<?php
require_once __DIR__ . '/../core/auth.php';
require_once __DIR__ . '/../core/permissions.php';
require_once __DIR__ . '/../core/helpers.php';
require_once __DIR__ . '/includes/admin-enhancements.php';
adminTrackActivity($conn);

requirePermission($conn, 'manage_settings');

$page_title = 'Site Settings';

/* ---------------------------------------------------------------------------
 | Settings this page manages itself. Older databases may not have them yet:
 | each missing one is added once with its default value.
 * ------------------------------------------------------------------------- */
$default_settings = [
    'app_playstore_url' => ['type' => 'url',    'group' => 'app',        'value' => ''],
    'site_logo'         => ['type' => 'image',  'group' => 'appearance', 'value' => ''],
    'site_favicon'      => ['type' => 'image',  'group' => 'appearance', 'value' => ''],
    'primary_color'     => ['type' => 'color',  'group' => 'appearance', 'value' => '#663201'],
    'secondary_color'   => ['type' => 'color',  'group' => 'appearance', 'value' => '#fd6501'],
    'font_body'         => ['type' => 'select', 'group' => 'appearance', 'value' => ''],
    'font_heading'      => ['type' => 'select', 'group' => 'appearance', 'value' => ''],
    'font_size_base'    => ['type' => 'select', 'group' => 'appearance', 'value' => ''],
    'heading_weight'    => ['type' => 'select', 'group' => 'appearance', 'value' => ''],
    'heading_style'     => ['type' => 'select', 'group' => 'appearance', 'value' => ''],
    'heading_case'      => ['type' => 'select', 'group' => 'appearance', 'value' => ''],
];
foreach ($default_settings as $key => $def) {
    $stmt = $conn->prepare("SELECT id FROM site_settings WHERE setting_key = ?");
    $stmt->bind_param("s", $key);
    $stmt->execute();
    $missing = $stmt->get_result()->num_rows === 0;
    $stmt->close();
    if (!$missing) continue;

    try {
        $stmt = $conn->prepare("INSERT INTO site_settings (setting_key, setting_value, setting_type, setting_group) VALUES (?, ?, ?, ?)");
    } catch (Throwable $e) {
        $stmt = false;
    }
    if ($stmt) {
        $stmt->bind_param("ssss", $key, $def['value'], $def['type'], $def['group']);
    } else {
        // Table without type/group columns: store the key and value alone.
        $stmt = $conn->prepare("INSERT INTO site_settings (setting_key, setting_value) VALUES (?, ?)");
        $stmt->bind_param("ss", $key, $def['value']);
    }
    $stmt->execute();
    $stmt->close();
}

// Shown in the Appearance tab with their own controls, never as plain fields.
$appearance_keys = array_keys(array_filter($default_settings, fn($d) => $d['group'] === 'appearance'));
$choice_options  = appearanceChoiceOptions();

/** Save one setting, adding it if missing. */
function settingsSave(mysqli $conn, string $key, string $value): void {
    $stmt = $conn->prepare("SELECT id FROM site_settings WHERE setting_key = ?");
    $stmt->bind_param("s", $key);
    $stmt->execute();
    $exists = $stmt->get_result()->num_rows > 0;
    $stmt->close();

    $stmt = $exists
        ? $conn->prepare("UPDATE site_settings SET setting_value = ? WHERE setting_key = ?")
        : $conn->prepare("INSERT INTO site_settings (setting_value, setting_key) VALUES (?, ?)");
    $stmt->bind_param("ss", $value, $key);
    $stmt->execute();
    $stmt->close();
}

/**
 * Store an uploaded logo or favicon in uploads/logos/ and return its path,
 * '' when no file was chosen, or an error message through $error.
 */
function settingsUploadImage(string $field, array $extensions, int $maxBytes, ?string &$error): string {
    $error = null;
    if (empty($_FILES[$field]) || (int)($_FILES[$field]['error'] ?? UPLOAD_ERR_NO_FILE) === UPLOAD_ERR_NO_FILE) {
        return '';
    }

    $result = uploadFile($_FILES[$field], 'logos', $extensions, $maxBytes);
    if (empty($result['success'])) {
        $error = $result['message'] ?? 'Upload failed.';
        return '';
    }

    // The extension says image; make sure the content agrees.
    if (@getimagesize($result['path']) === false) {
        @unlink($result['path']);
        $error = 'That file is not a readable image.';
        return '';
    }

    return 'uploads/logos/' . $result['filename'];
}

/* ---------------------------------------------------------------------------
 | Save
 * ------------------------------------------------------------------------- */
$active_tab = preg_replace('/[^a-z0-9_-]/', '', strtolower($_GET['tab'] ?? ''));

if ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['action'] ?? '') === 'update_settings') {
    $active_tab = preg_replace('/[^a-z0-9_-]/', '', strtolower($_POST['active_tab'] ?? ''));
    $redirect   = 'settings.php' . ($active_tab !== '' ? '?tab=' . urlencode($active_tab) : '');

    if (!validateCSRFToken((string)($_POST['csrf_token'] ?? ''))) {
        setFlashMessage('error', 'Your session expired before saving. Please try again.');
        header('Location: ' . $redirect);
        exit();
    }

    $problems = [];

    foreach (($_POST['settings'] ?? []) as $key => $value) {
        $key   = (string)$key;
        $value = is_array($value) ? '' : trim((string)$value);

        if (in_array($key, ['primary_color', 'secondary_color'], true)) {
            if (!preg_match('/^#[0-9a-f]{6}$/i', $value)) {
                $problems[] = ucwords(str_replace('_', ' ', $key)) . ' must be a colour like #fd6501.';
                continue;
            }
            settingsSave($conn, $key, strtolower($value));
            continue;
        }

        if (isset($choice_options[$key])) {
            if (array_key_exists($value, $choice_options[$key])) {
                settingsSave($conn, $key, $value);
            }
            continue;
        }

        if (in_array($key, ['site_logo', 'site_favicon'], true) || !preg_match('/^[a-z0-9_]+$/i', $key)) {
            continue; // images are uploaded below; ignore anything malformed
        }

        settingsSave($conn, $key, clean($conn, $value));
    }

    // Logo
    $error = null;
    if (!empty($_POST['reset_logo'])) {
        settingsSave($conn, 'site_logo', '');
    } elseif (($path = settingsUploadImage('site_logo_file', ['png', 'jpg', 'jpeg', 'webp', 'gif'], 2 * 1024 * 1024, $error)) !== '') {
        settingsSave($conn, 'site_logo', $path);
    } elseif ($error) {
        $problems[] = 'Logo: ' . $error;
    }

    // Favicon
    $error = null;
    if (!empty($_POST['reset_favicon'])) {
        settingsSave($conn, 'site_favicon', '');
    } elseif (($path = settingsUploadImage('site_favicon_file', ['png', 'ico'], 512 * 1024, $error)) !== '') {
        settingsSave($conn, 'site_favicon', $path);
    } elseif ($error) {
        $problems[] = 'Favicon: ' . $error;
    }

    if ($problems) {
        setFlashMessage('error', 'Settings saved, except: ' . implode(' ', array_map('htmlspecialchars', $problems)));
    } else {
        setFlashMessage('success', 'Settings saved. Changes are live on the website now.');
    }
    header('Location: ' . $redirect);
    exit();
}

/* ---------------------------------------------------------------------------
 | Load
 * ------------------------------------------------------------------------- */
$all_settings      = [];
$settings_by_group = [];
$result = $conn->query("SELECT * FROM site_settings ORDER BY setting_group, setting_key");
while ($result && $row = $result->fetch_assoc()) {
    $all_settings[$row['setting_key']] = $row['setting_value'] ?? '';
    if (in_array($row['setting_key'], $appearance_keys, true)) {
        continue;
    }
    $group = ($row['setting_group'] ?? '') ?: 'general';
    $settings_by_group[$group][] = $row;
}
$settings_by_group += ['appearance' => []]; // always show the Appearance tab

$group_info = [
    'general'    => ['icon' => 'fa-gear',          'title' => 'General',          'desc' => 'Site name, tagline and description.'],
    'appearance' => ['icon' => 'fa-palette',       'title' => 'Appearance',       'desc' => 'Logo, favicon, colours and fonts.'],
    'contact'    => ['icon' => 'fa-address-card',  'title' => 'Contact',          'desc' => 'Email, phone and address shown on the site.'],
    'social'     => ['icon' => 'fa-share-nodes',   'title' => 'Social media',     'desc' => 'Links to your social media pages.'],
    'footer'     => ['icon' => 'fa-table-columns', 'title' => 'Footer',           'desc' => 'Text shown at the bottom of every page.'],
    'app'        => ['icon' => 'fa-mobile-screen', 'title' => 'Mobile app',       'desc' => 'Google Play link for the Elevate Her 360 app.'],
    'email'      => ['icon' => 'fa-envelope',      'title' => 'Email',            'desc' => 'How the site sends email.'],
    'features'   => ['icon' => 'fa-toggle-on',     'title' => 'Features',         'desc' => 'Turn parts of the site on or off.'],
    'analytics'  => ['icon' => 'fa-chart-line',    'title' => 'Analytics',        'desc' => 'Tracking and measurement codes.'],
    'seo'        => ['icon' => 'fa-magnifying-glass', 'title' => 'SEO',           'desc' => 'How the site appears in search engines.'],
];

// Known groups first, in the order above; any others after them.
uksort($settings_by_group, function ($a, $b) use ($group_info) {
    $order = array_flip(array_keys($group_info));
    return ($order[$a] ?? 999) <=> ($order[$b] ?? 999) ?: strcmp($a, $b);
});
if (!isset($settings_by_group[$active_tab])) {
    $active_tab = array_key_first($settings_by_group);
}

$setting_help = [
    'app_playstore_url' => 'Google Play link for the Elevate Her 360 app, e.g. https://play.google.com/store/apps/details?id=... When set, a "Get it on Google Play" button appears in the site footer. Leave empty to hide it.',
];

/** One ordinary setting's input. */
function settingsField(array $setting, array $help): void {
    $key   = $setting['setting_key'];
    $type  = $setting['setting_type'] ?? 'text';
    $value = $setting['setting_value'] ?? '';
    $name  = 'settings[' . htmlspecialchars($key) . ']';
    $id    = 'set-' . htmlspecialchars($key);
    $label = ucwords(str_replace('_', ' ', $key));
    ?>
    <div class="form-group set-field">
        <?php if ($type === 'checkbox'): ?>
            <label class="set-switch" for="<?php echo $id; ?>">
                <input type="hidden" name="<?php echo $name; ?>" value="0">
                <input type="checkbox" id="<?php echo $id; ?>" name="<?php echo $name; ?>" value="1" <?php echo $value == '1' ? 'checked' : ''; ?>>
                <span class="set-switch-track" aria-hidden="true"></span>
                <span class="set-switch-label"><?php echo htmlspecialchars($label); ?></span>
            </label>
        <?php else: ?>
            <label for="<?php echo $id; ?>"><?php echo htmlspecialchars($label); ?></label>
            <?php if ($type === 'textarea'): ?>
                <textarea id="<?php echo $id; ?>" name="<?php echo $name; ?>" rows="4"><?php echo htmlspecialchars($value); ?></textarea>
            <?php elseif ($type === 'color'): ?>
                <div class="set-color">
                    <input type="color" id="<?php echo $id; ?>" name="<?php echo $name; ?>" value="<?php echo htmlspecialchars($value ?: '#2563eb'); ?>">
                    <input type="text" class="set-color-hex" value="<?php echo htmlspecialchars($value ?: '#2563eb'); ?>" maxlength="7" aria-label="<?php echo htmlspecialchars($label); ?> hex code">
                </div>
            <?php else:
                $inputType = in_array($type, ['number', 'email', 'url'], true) ? $type : 'text';
                $placeholder = ['email' => 'email@example.com', 'url' => 'https://'][$type] ?? '';
            ?>
                <input type="<?php echo $inputType; ?>" id="<?php echo $id; ?>" name="<?php echo $name; ?>" value="<?php echo htmlspecialchars($value); ?>"<?php if ($placeholder): ?> placeholder="<?php echo $placeholder; ?>"<?php endif; ?>>
            <?php endif; ?>
        <?php endif; ?>
        <?php if (!empty($help[$key])): ?>
            <small><?php echo htmlspecialchars($help[$key]); ?></small>
        <?php else: ?>
            <small class="set-key"><?php echo htmlspecialchars($key); ?></small>
        <?php endif; ?>
    </div>
    <?php
}

/** A select for one appearance choice. */
function settingsChoice(string $key, string $label, array $options, string $current, string $hint = ''): void {
    $fonts = appearanceFontOptions();
    ?>
    <div class="form-group">
        <label for="set-<?php echo $key; ?>"><?php echo htmlspecialchars($label); ?></label>
        <select id="set-<?php echo $key; ?>" name="settings[<?php echo $key; ?>]" data-preview="<?php echo $key; ?>">
            <?php foreach ($options as $value => $text):
                $font = $fonts[$value] ?? null; ?>
                <option value="<?php echo htmlspecialchars($value); ?>"
                    <?php if ($font): ?>data-stack="<?php echo htmlspecialchars($font['stack']); ?>" data-google="<?php echo htmlspecialchars((string)$font['google']); ?>"<?php endif; ?>
                    <?php echo (string)$value === $current ? 'selected' : ''; ?>><?php echo htmlspecialchars($text); ?></option>
            <?php endforeach; ?>
        </select>
        <?php if ($hint !== ''): ?><small><?php echo htmlspecialchars($hint); ?></small><?php endif; ?>
    </div>
    <?php
}

$current_choice = [];
foreach ($choice_options as $key => $options) {
    $v = trim((string)($all_settings[$key] ?? ''));
    $current_choice[$key] = array_key_exists($v, $options) ? $v : '';
}
$primary   = preg_match('/^#[0-9a-f]{6}$/i', $all_settings['primary_color'] ?? '') ? $all_settings['primary_color'] : '#663201';
$secondary = preg_match('/^#[0-9a-f]{6}$/i', $all_settings['secondary_color'] ?? '') ? $all_settings['secondary_color'] : '#fd6501';
$logo_src  = siteLogoUrl($conn, '../');
$fav_value = trim((string)($all_settings['site_favicon'] ?? ''));
$fav_src   = $fav_value === '' ? '../assets/img/favicon.png'
           : (preg_match('#^(https?:)?//|^/#i', $fav_value) ? $fav_value : '../' . $fav_value);
$preview_fonts_url = appearanceGoogleFontsUrl(array_filter([$current_choice['font_body'], $current_choice['font_heading']]));

$extra_js = '';
include 'layout/header.php';
include 'layout/sidebar.php';
?>
<?php if ($preview_fonts_url !== ''): ?>
<link rel="stylesheet" href="<?php echo htmlspecialchars($preview_fonts_url); ?>">
<?php endif; ?>

<div class="content-header">
    <div>
        <h2><i class="fas fa-sliders"></i> Site Settings</h2>
        <p class="page-subtitle">Manage how the website looks and the details it shows to visitors.</p>
    </div>
    <button type="submit" form="settingsForm" class="btn btn-primary"><i class="fas fa-floppy-disk"></i> Save changes</button>
</div>

<?php $flash = getFlashMessage(); if ($flash): ?>
    <div class="alert alert-<?php echo htmlspecialchars($flash['type']); ?>">
        <i class="fas <?php echo $flash['type'] === 'success' ? 'fa-circle-check' : 'fa-circle-exclamation'; ?>" style="margin-top:3px"></i>
        <span><?php echo $flash['message']; ?></span>
    </div>
<?php endif; ?>

<form id="settingsForm" method="POST" enctype="multipart/form-data" class="set-layout">
    <input type="hidden" name="action" value="update_settings">
    <input type="hidden" name="csrf_token" value="<?php echo htmlspecialchars(generateCSRFToken()); ?>">
    <input type="hidden" name="active_tab" id="activeTab" value="<?php echo htmlspecialchars($active_tab); ?>">

    <nav class="set-nav" role="tablist" aria-label="Settings sections">
        <?php foreach ($settings_by_group as $group => $settings):
            $info = $group_info[$group] ?? ['icon' => 'fa-circle-dot', 'title' => ucfirst($group), 'desc' => '']; ?>
            <button type="button" role="tab" class="set-nav-item <?php echo $group === $active_tab ? 'active' : ''; ?>"
                    data-tab="<?php echo htmlspecialchars($group); ?>" aria-selected="<?php echo $group === $active_tab ? 'true' : 'false'; ?>">
                <span class="set-nav-icon"><i class="fas <?php echo $info['icon']; ?>"></i></span>
                <span class="set-nav-text">
                    <strong><?php echo htmlspecialchars($info['title']); ?></strong>
                    <?php if ($info['desc'] !== ''): ?><small><?php echo htmlspecialchars($info['desc']); ?></small><?php endif; ?>
                </span>
            </button>
        <?php endforeach; ?>
    </nav>

    <div class="set-panels">
        <?php foreach ($settings_by_group as $group => $settings):
            $info = $group_info[$group] ?? ['icon' => 'fa-circle-dot', 'title' => ucfirst($group), 'desc' => '']; ?>
            <section class="set-panel <?php echo $group === $active_tab ? 'active' : ''; ?>" id="panel-<?php echo htmlspecialchars($group); ?>" role="tabpanel">

            <?php if ($group === 'appearance'): ?>

                <!-- Brand -->
                <div class="card set-card">
                    <div class="set-card-head">
                        <h3><i class="fas fa-image"></i> Brand</h3>
                        <p>Upload the logo shown in the site header and admin, and the small icon shown in browser tabs.</p>
                    </div>
                    <div class="set-grid-2">
                        <div class="set-upload">
                            <span class="set-upload-label">Logo</span>
                            <div class="set-upload-preview set-upload-preview--logo">
                                <img src="<?php echo htmlspecialchars($logo_src); ?>" alt="Current logo" id="logoPreview">
                            </div>
                            <label class="set-drop" for="site_logo_file">
                                <i class="fas fa-cloud-arrow-up"></i>
                                <span><strong>Choose a logo</strong> or drop it here</span>
                                <small>PNG, JPG, WebP or GIF, up to 2 MB. A transparent PNG about 400&times;120 px looks best.</small>
                                <input type="file" id="site_logo_file" name="site_logo_file" accept=".png,.jpg,.jpeg,.webp,.gif,image/png,image/jpeg,image/webp,image/gif" data-preview-target="logoPreview">
                            </label>
                            <span class="set-file-name" data-for="site_logo_file"></span>
                            <?php if (trim((string)($all_settings['site_logo'] ?? '')) !== ''): ?>
                                <label class="set-check"><input type="checkbox" name="reset_logo" value="1"> Use the default WITU logo instead</label>
                            <?php endif; ?>
                        </div>

                        <div class="set-upload">
                            <span class="set-upload-label">Favicon</span>
                            <div class="set-upload-preview set-upload-preview--icon">
                                <div class="set-tab-mock">
                                    <img src="<?php echo htmlspecialchars($fav_src); ?>" alt="Current favicon" id="faviconPreview">
                                    <span><?php echo htmlspecialchars($all_settings['site_name'] ?? 'WITU'); ?></span>
                                </div>
                            </div>
                            <label class="set-drop" for="site_favicon_file">
                                <i class="fas fa-cloud-arrow-up"></i>
                                <span><strong>Choose a favicon</strong> or drop it here</span>
                                <small>Square PNG (at least 64&times;64 px) or ICO, up to 512 KB.</small>
                                <input type="file" id="site_favicon_file" name="site_favicon_file" accept=".png,.ico,image/png,image/x-icon,image/vnd.microsoft.icon" data-preview-target="faviconPreview">
                            </label>
                            <span class="set-file-name" data-for="site_favicon_file"></span>
                            <?php if ($fav_value !== ''): ?>
                                <label class="set-check"><input type="checkbox" name="reset_favicon" value="1"> Use the default favicon instead</label>
                            <?php endif; ?>
                        </div>
                    </div>
                </div>

                <!-- Colours -->
                <div class="card set-card">
                    <div class="set-card-head">
                        <h3><i class="fas fa-droplet"></i> Colours</h3>
                        <p>Used by site pop-ups and a few buttons. Most of the website keeps its built-in orange design.</p>
                    </div>
                    <div class="set-grid-2">
                        <div class="form-group">
                            <label for="set-primary_color">Primary colour</label>
                            <div class="set-color">
                                <input type="color" id="set-primary_color" name="settings[primary_color]" value="<?php echo htmlspecialchars($primary); ?>" data-preview="primary_color">
                                <input type="text" class="set-color-hex" value="<?php echo htmlspecialchars($primary); ?>" maxlength="7" aria-label="Primary colour hex code">
                            </div>
                        </div>
                        <div class="form-group">
                            <label for="set-secondary_color">Accent colour</label>
                            <div class="set-color">
                                <input type="color" id="set-secondary_color" name="settings[secondary_color]" value="<?php echo htmlspecialchars($secondary); ?>" data-preview="secondary_color">
                                <input type="text" class="set-color-hex" value="<?php echo htmlspecialchars($secondary); ?>" maxlength="7" aria-label="Accent colour hex code">
                            </div>
                        </div>
                    </div>
                </div>

                <!-- Typography -->
                <div class="card set-card">
                    <div class="set-card-head">
                        <h3><i class="fas fa-font"></i> Typography</h3>
                        <p>Fonts and text size for the public website. &ldquo;Theme default&rdquo; keeps the current design.</p>
                    </div>
                    <div class="set-type-layout">
                        <div class="set-type-fields">
                            <div class="set-grid-2">
                                <?php settingsChoice('font_body', 'Body text font', $choice_options['font_body'], $current_choice['font_body']); ?>
                                <?php settingsChoice('font_heading', 'Heading font', $choice_options['font_heading'], $current_choice['font_heading']); ?>
                            </div>
                            <?php settingsChoice('font_size_base', 'Text size', $choice_options['font_size_base'], $current_choice['font_size_base'], 'Scales body text and headings across the site.'); ?>
                            <div class="set-grid-3">
                                <?php settingsChoice('heading_weight', 'Heading weight', $choice_options['heading_weight'], $current_choice['heading_weight']); ?>
                                <?php settingsChoice('heading_style', 'Heading style', $choice_options['heading_style'], $current_choice['heading_style']); ?>
                                <?php settingsChoice('heading_case', 'Heading letters', $choice_options['heading_case'], $current_choice['heading_case']); ?>
                            </div>
                        </div>

                        <div class="set-preview" id="typePreview" aria-label="Preview">
                            <span class="set-preview-tag">Live preview</span>
                            <img src="<?php echo htmlspecialchars($logo_src); ?>" alt="" class="set-preview-logo" id="previewLogo">
                            <span class="set-preview-eyebrow">What we do</span>
                            <h1 class="set-preview-h1">Empowering women through technology</h1>
                            <h3 class="set-preview-h3">Digital skills for every girl</h3>
                            <p class="set-preview-p">We equip women and girls with digital skills, networks and pathways to dignified work across Uganda.</p>
                            <span class="set-preview-btn">Join a programme</span>
                        </div>
                    </div>
                </div>

                <?php if ($settings): ?>
                    <div class="card set-card">
                        <div class="set-card-head"><h3><i class="fas fa-ellipsis"></i> More appearance settings</h3></div>
                        <div class="set-fields"><?php foreach ($settings as $setting) settingsField($setting, $setting_help); ?></div>
                    </div>
                <?php endif; ?>

            <?php else: ?>

                <div class="card set-card">
                    <div class="set-card-head">
                        <h3><i class="fas <?php echo $info['icon']; ?>"></i> <?php echo htmlspecialchars($info['title']); ?></h3>
                        <?php if ($info['desc'] !== ''): ?><p><?php echo htmlspecialchars($info['desc']); ?></p><?php endif; ?>
                    </div>
                    <div class="set-fields">
                        <?php foreach ($settings as $setting) settingsField($setting, $setting_help); ?>
                    </div>
                </div>

            <?php endif; ?>
            </section>
        <?php endforeach; ?>

        <div class="set-savebar">
            <span class="set-savebar-note" id="unsavedNote" hidden><i class="fas fa-circle"></i> You have unsaved changes</span>
            <button type="submit" class="btn btn-primary btn-lg"><i class="fas fa-floppy-disk"></i> Save changes</button>
        </div>
    </div>
</form>

<style>
.set-layout { display: grid; grid-template-columns: 270px minmax(0, 1fr); gap: 24px; align-items: start; }

.set-nav { position: sticky; top: calc(var(--header-height) + 20px); display: flex; flex-direction: column; gap: 4px; padding: 8px; background: #fff; border: 1px solid var(--line); border-radius: 12px; box-shadow: var(--shadow); }
.set-nav-item { display: flex; align-items: flex-start; gap: 12px; width: 100%; padding: 10px 12px; border: 0; border-radius: 9px; background: transparent; text-align: left; cursor: pointer; color: var(--ink-2); transition: background .15s ease; }
.set-nav-item:hover { background: #f6f7f9; }
.set-nav-item.active { background: var(--primary-soft); }
.set-nav-icon { flex: 0 0 34px; height: 34px; display: inline-flex; align-items: center; justify-content: center; border-radius: 9px; background: #f2f4f7; color: var(--muted); font-size: 14px; }
.set-nav-item.active .set-nav-icon { background: var(--primary-color); color: #fff; }
.set-nav-text { display: flex; flex-direction: column; min-width: 0; }
.set-nav-text strong { font-size: 14px; color: var(--ink); font-weight: 600; }
.set-nav-text small { font-size: 12px; color: var(--muted); line-height: 1.4; margin-top: 2px; }

.set-panel { display: none; }
.set-panel.active { display: block; animation: setFade .2s ease; }
@keyframes setFade { from { opacity: 0; transform: translateY(4px); } to { opacity: 1; transform: none; } }

.set-card { margin-bottom: 20px; }
.set-card-head { margin-bottom: 20px; padding-bottom: 16px; border-bottom: 1px solid var(--line-soft); }
.set-card-head h3 { display: flex; align-items: center; gap: 10px; font-size: 16px; margin: 0; }
.set-card-head h3 i { color: var(--primary-color); font-size: 15px; }
.set-card-head p { margin: 6px 0 0; color: var(--muted); font-size: 13px; }

.set-fields { display: grid; grid-template-columns: repeat(auto-fill, minmax(320px, 1fr)); gap: 4px 24px; }
.set-fields .form-group:has(textarea) { grid-column: 1 / -1; }
.set-key { font-family: ui-monospace, SFMono-Regular, Consolas, monospace; font-size: 11px !important; color: #98a2b3 !important; }
.set-grid-2 { display: grid; grid-template-columns: repeat(2, minmax(0, 1fr)); gap: 0 20px; }
.set-grid-3 { display: grid; grid-template-columns: repeat(auto-fit, minmax(150px, 1fr)); gap: 0 16px; }

/* uploads */
.set-upload { display: flex; flex-direction: column; gap: 10px; }
.set-upload-label { font-weight: 600; font-size: 13px; color: var(--ink); }
.set-upload-preview { display: flex; align-items: center; justify-content: center; height: 120px; border: 1px solid var(--line); border-radius: 10px;
    background-color: #fff; background-image: linear-gradient(45deg, #f2f4f7 25%, transparent 25%), linear-gradient(-45deg, #f2f4f7 25%, transparent 25%), linear-gradient(45deg, transparent 75%, #f2f4f7 75%), linear-gradient(-45deg, transparent 75%, #f2f4f7 75%);
    background-size: 16px 16px; background-position: 0 0, 0 8px, 8px -8px, -8px 0; }
.set-upload-preview--logo img { max-height: 80px; max-width: 85%; object-fit: contain; }
.set-tab-mock { display: flex; align-items: center; gap: 10px; min-width: 200px; max-width: 85%; padding: 10px 14px; background: #fff; border: 1px solid var(--line); border-radius: 10px 10px 0 0; box-shadow: var(--shadow); font-size: 13px; color: var(--ink-2); }
.set-tab-mock img { width: 20px; height: 20px; object-fit: contain; }
.set-tab-mock span { white-space: nowrap; overflow: hidden; text-overflow: ellipsis; }
.set-drop { position: relative; display: flex; flex-direction: column; align-items: center; gap: 4px; padding: 18px 16px; text-align: center; border: 1.5px dashed #d0d5dd; border-radius: 10px; background: #fcfcfd; cursor: pointer; transition: border-color .15s ease, background .15s ease; font-weight: 400 !important; }
.set-drop:hover, .set-drop.dragover { border-color: var(--primary-color); background: var(--primary-soft); }
.set-drop i { font-size: 22px; color: var(--primary-color); margin-bottom: 4px; }
.set-drop span { font-size: 13px; color: var(--ink-2); }
.set-drop strong { color: var(--primary-color); }
.set-drop small { font-size: 12px; color: var(--muted); }
.set-drop input[type="file"] { position: absolute; inset: 0; opacity: 0; cursor: pointer; width: 100%; }
.set-file-name { font-size: 12px; color: #067647; font-weight: 600; }
.set-file-name:empty { display: none; }
.set-check { display: inline-flex; align-items: center; gap: 8px; font-size: 13px; font-weight: 500 !important; color: var(--ink-2) !important; cursor: pointer; }

/* colours */
.set-color { display: flex; align-items: center; gap: 10px; }
.set-color input[type="color"] { width: 48px; height: 40px; padding: 3px; border: 1px solid #d0d5dd; border-radius: 8px; background: #fff; cursor: pointer; }
.set-color .set-color-hex { flex: 1; font-family: ui-monospace, SFMono-Regular, Consolas, monospace; text-transform: lowercase; }

/* switches */
.set-switch { display: inline-flex !important; align-items: center; gap: 12px; cursor: pointer; margin: 0 !important; }
.set-switch input[type="checkbox"] { position: absolute; opacity: 0; width: 1px; height: 1px; }
.set-switch-track { position: relative; width: 40px; height: 22px; border-radius: 999px; background: #d0d5dd; transition: background .15s ease; flex: 0 0 auto; }
.set-switch-track::after { content: ''; position: absolute; top: 3px; left: 3px; width: 16px; height: 16px; border-radius: 50%; background: #fff; box-shadow: 0 1px 2px rgba(16,24,40,.2); transition: transform .15s ease; }
.set-switch input:checked + .set-switch-track { background: var(--primary-color); }
.set-switch input:checked + .set-switch-track::after { transform: translateX(18px); }
.set-switch input:focus-visible + .set-switch-track { box-shadow: 0 0 0 4px var(--primary-ring); }
.set-switch-label { font-weight: 600; color: var(--ink); }

/* typography preview */
.set-type-layout { display: grid; grid-template-columns: minmax(0, 1fr) minmax(0, 380px); gap: 24px; align-items: start; }
.set-preview { position: relative; padding: 28px 24px 26px; border-radius: 12px; background: linear-gradient(160deg, #1a1a1a, #2b2b2b); color: #fff; overflow: hidden; font-family: Arial, Helvetica, sans-serif; font-size: 16px; }
.set-preview::after { content: ''; position: absolute; right: -60px; top: 0; bottom: 0; width: 45%; background: var(--pv-primary, #fd6501); opacity: .1; clip-path: polygon(28% 0, 100% 0, 100% 100%, 0% 100%); }
.set-preview-tag { position: absolute; top: 10px; right: 12px; font-size: 10px; letter-spacing: .08em; text-transform: uppercase; color: rgba(255,255,255,.55); font-family: 'Inter', sans-serif; z-index: 1; }
.set-preview-logo { display: block; height: 30px; max-width: 140px; object-fit: contain; margin-bottom: 18px; background: #fff; border-radius: 6px; padding: 4px 8px; }
.set-preview-eyebrow { display: block; font-size: .65em; font-weight: 700; letter-spacing: .22em; text-transform: uppercase; color: var(--pv-secondary, #fd6501); margin-bottom: 10px; }
.set-preview-h1 { color: #fff; font-size: 1.75em; line-height: 1.15; font-weight: 900; margin: 0 0 10px; letter-spacing: 0; }
.set-preview-h3 { color: rgba(255,255,255,.9); font-size: 1.05em; font-weight: 700; margin: 0 0 8px; }
.set-preview-p { color: rgba(255,255,255,.72); font-size: 1em; line-height: 1.6; margin: 0 0 18px; }
.set-preview-btn { position: relative; z-index: 1; display: inline-block; padding: .6em 1.2em; border-radius: 8px; background: var(--pv-primary, #fd6501); color: #fff; font-weight: 700; font-size: .9em; }

/* save bar */
.set-savebar { position: sticky; bottom: 0; z-index: 5; display: flex; align-items: center; justify-content: flex-end; gap: 16px; margin-top: 4px; padding: 14px 18px; background: rgba(255,255,255,.95); backdrop-filter: blur(6px); border: 1px solid var(--line); border-radius: 12px; box-shadow: 0 -6px 20px -10px rgba(16,24,40,.2); }
.set-savebar-note { margin-right: auto; font-size: 13px; color: #b54708; font-weight: 600; display: inline-flex; align-items: center; gap: 8px; }
.set-savebar-note i { font-size: 8px; }
.set-savebar-note[hidden] { display: none; }

@media (max-width: 1200px) {
    .set-type-layout { grid-template-columns: 1fr; }
}
@media (max-width: 900px) {
    .set-layout { grid-template-columns: minmax(0, 1fr); }
    .set-nav { min-width: 0; }
    .set-nav { position: static; flex-direction: row; overflow-x: auto; -webkit-overflow-scrolling: touch; }
    .set-nav-item { flex: 0 0 auto; width: auto; align-items: center; }
    .set-nav-text small { display: none; }
}
@media (max-width: 640px) {
    .set-grid-2 { grid-template-columns: 1fr; row-gap: 20px; }
    .set-fields { grid-template-columns: 1fr; }
    .set-savebar .btn { flex: 1; }
}
</style>

<script>
(function () {
    const form = document.getElementById('settingsForm');
    const activeTab = document.getElementById('activeTab');

    // Tabs
    function showTab(name) {
        document.querySelectorAll('.set-nav-item').forEach(b => {
            const on = b.dataset.tab === name;
            b.classList.toggle('active', on);
            b.setAttribute('aria-selected', on ? 'true' : 'false');
        });
        document.querySelectorAll('.set-panel').forEach(p => p.classList.toggle('active', p.id === 'panel-' + name));
        activeTab.value = name;
        const url = new URL(window.location.href);
        url.searchParams.set('tab', name);
        history.replaceState(null, '', url);
    }
    document.querySelectorAll('.set-nav-item').forEach(b => b.addEventListener('click', () => showTab(b.dataset.tab)));

    // Colour pickers and their hex boxes stay in step
    document.querySelectorAll('.set-color').forEach(wrap => {
        const picker = wrap.querySelector('input[type="color"]');
        const hex = wrap.querySelector('.set-color-hex');
        picker.addEventListener('input', () => { hex.value = picker.value; updatePreview(); });
        hex.addEventListener('input', () => {
            let v = hex.value.trim();
            if (v && v[0] !== '#') v = '#' + v;
            if (/^#[0-9a-f]{6}$/i.test(v)) { picker.value = v.toLowerCase(); markChanged(); updatePreview(); }
        });
    });

    // Uploads: show the chosen file name and a preview; allow drag and drop
    document.querySelectorAll('.set-drop input[type="file"]').forEach(input => {
        const drop = input.closest('.set-drop');
        const nameEl = document.querySelector('.set-file-name[data-for="' + input.id + '"]');
        const target = document.getElementById(input.dataset.previewTarget);
        input.addEventListener('change', () => {
            const file = input.files && input.files[0];
            nameEl.textContent = file ? 'Selected: ' + file.name + ' (saved when you click Save changes)' : '';
            if (file && target && file.type.startsWith('image/')) {
                const url = URL.createObjectURL(file);
                target.src = url;
                if (input.id === 'site_logo_file') document.getElementById('previewLogo').src = url;
            }
        });
        ['dragenter', 'dragover'].forEach(ev => drop.addEventListener(ev, () => drop.classList.add('dragover')));
        ['dragleave', 'drop'].forEach(ev => drop.addEventListener(ev, () => drop.classList.remove('dragover')));
    });

    // Typography preview
    const preview = document.getElementById('typePreview');
    const loaded = new Set();
    function loadFont(option) {
        const spec = option && option.dataset.google;
        if (!spec || loaded.has(spec)) return;
        loaded.add(spec);
        const link = document.createElement('link');
        link.rel = 'stylesheet';
        link.href = 'https://fonts.googleapis.com/css2?family=' + spec + '&display=swap';
        document.head.appendChild(link);
    }
    function sel(key) { return document.getElementById('set-' + key); }
    function updatePreview() {
        if (!preview) return;
        const body = sel('font_body').selectedOptions[0];
        const head = sel('font_heading').selectedOptions[0];
        loadFont(body); loadFont(head);
        const bodyStack = (body && body.dataset.stack) || 'Arial, Helvetica, sans-serif';
        const headStack = (head && head.dataset.stack) || bodyStack;
        preview.style.fontFamily = bodyStack;
        preview.style.fontSize = (sel('font_size_base').value || '16') + 'px';
        preview.style.setProperty('--pv-primary', sel('primary_color') ? sel('primary_color').value : '#fd6501');
        preview.style.setProperty('--pv-secondary', sel('secondary_color') ? sel('secondary_color').value : '#fd6501');
        preview.querySelectorAll('h1, h3').forEach(h => {
            h.style.fontFamily = headStack;
            h.style.fontWeight = sel('heading_weight').value || '';
            h.style.fontStyle = sel('heading_style').value || '';
            h.style.textTransform = sel('heading_case').value || '';
        });
    }
    if (preview) {
        ['font_body', 'font_heading', 'font_size_base', 'heading_weight', 'heading_style', 'heading_case']
            .forEach(k => sel(k).addEventListener('change', updatePreview));
        updatePreview();
    }

    // Unsaved changes warning
    let changed = false;
    const note = document.getElementById('unsavedNote');
    function markChanged() { changed = true; note.hidden = false; }
    form.addEventListener('change', markChanged);
    form.addEventListener('input', e => { if (e.target.matches('input[type="text"], input[type="url"], input[type="email"], input[type="number"], textarea')) markChanged(); });
    form.addEventListener('submit', () => { changed = false; });
    window.addEventListener('beforeunload', e => { if (changed) { e.preventDefault(); e.returnValue = ''; } });
})();
</script>

<?php include 'layout/footer.php'; ?>
