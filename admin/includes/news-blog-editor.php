<?php
/**
 * Full-page post designer for admin/news-blog.php (?new=1 or ?edit=ID).
 * Expects $conn and $categories from news-blog.php. The builder itself is
 * assets/js/post-builder.js.
 */

$editPost = null;
if (isset($_GET['edit'])) {
    $editId = (int) $_GET['edit'];
    $stmt = $conn->prepare("SELECT * FROM news_blog WHERE id = ?");
    $stmt->bind_param('i', $editId);
    $stmt->execute();
    $editPost = $stmt->get_result()->fetch_assoc();
    if (!$editPost) {
        setFlashMessage('error', 'That post no longer exists.');
        header('Location: news-blog.php');
        exit();
    }
}

$builder = null;
if ($editPost && !empty($editPost['builder_json'])) {
    $decoded = json_decode((string) $editPost['builder_json'], true);
    $builder = is_array($decoded) ? $decoded : null;
}

$pbConfig = [
    'builder' => $builder,
    'legacyHtml' => $builder === null ? (string) ($editPost['content'] ?? '') : '',
    // Apache redirects ".php" URLs to clean ones, and a redirected upload arrives
    // as a GET without its file. PHP's built-in server has no rewrites, so it
    // needs the real file name.
    'uploadUrl' => PHP_SAPI === 'cli-server' ? 'ajax/blog-media-upload.php' : 'ajax/blog-media-upload',
    'csrf' => generateCSRFToken(),
    'media' => blogMediaClientConfig(),
];

$val = static fn (string $key, string $default = ''): string =>
    htmlspecialchars_decode((string) ($editPost[$key] ?? $default), ENT_QUOTES);
$publishedAt = $editPost && !empty($editPost['published_at'])
    ? date('Y-m-d\TH:i', strtotime((string) $editPost['published_at']))
    : date('Y-m-d\TH:i');

$page_title = $editPost ? 'Edit Post' : 'Create Post';

$extra_js = '<script>window.PB_CONFIG = '
    . json_encode($pbConfig, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_HEX_TAG | JSON_HEX_AMP)
    . ';</script>'
    . '<script src="../' . htmlspecialchars(versionedAsset('assets/js/post-builder.js')) . '"></script>';

include __DIR__ . '/../layout/header.php';
include __DIR__ . '/../layout/sidebar.php';

$flash = getFlashMessage();

$widgetGroups = [
    'Basic' => ['heading' => ['fa-heading', 'Heading'], 'text' => ['fa-paragraph', 'Text'], 'button' => ['fa-hand-pointer', 'Button'], 'quote' => ['fa-quote-left', 'Quote']],
    'Media' => ['image' => ['fa-image', 'Image'], 'gallery' => ['fa-images', 'Gallery'], 'video' => ['fa-film', 'Video'], 'audio' => ['fa-music', 'Audio'], 'file' => ['fa-file-arrow-down', 'File']],
    'Layout' => ['divider' => ['fa-minus', 'Divider'], 'spacer' => ['fa-arrows-up-down', 'Spacer'], 'html' => ['fa-code', 'HTML']],
];
?>
<link rel="stylesheet" href="../<?php echo htmlspecialchars(versionedAsset('assets/css/post-builder.css')); ?>">
<link rel="stylesheet" href="../<?php echo htmlspecialchars(versionedAsset('assets/css/post-builder-admin.css')); ?>">
<link rel="preconnect" href="https://fonts.googleapis.com">
<link rel="preconnect" href="https://fonts.gstatic.com" crossorigin>
<link href="https://fonts.googleapis.com/css2?family=Playfair+Display:wght@700;800&family=Source+Serif+4:wght@400;600&family=DM+Sans:wght@400;500;600;700&display=swap" rel="stylesheet">

<div class="content-header">
    <h2>
        <a href="news-blog.php" class="btn btn-sm" title="Back to all posts"><i class="fas fa-arrow-left"></i></a>
        <i class="fas fa-pen-ruler" style="color:#f86505"></i>
        <?php echo $editPost ? 'Edit Post' : 'Create Post'; ?>
    </h2>
    <?php if ($editPost && $editPost['status'] === 'published'): ?>
        <a class="btn" href="../blog-post.php?slug=<?php echo urlencode((string) $editPost['slug']); ?>" target="_blank">
            <i class="fas fa-up-right-from-square"></i> View live post
        </a>
    <?php endif; ?>
</div>

<?php if ($flash): ?>
    <div class="alert alert-<?php echo htmlspecialchars($flash['type']); ?>">
        <i class="fas fa-<?php echo $flash['type'] === 'success' ? 'check-circle' : 'exclamation-circle'; ?>"></i>
        <?php echo $flash['message']; ?>
    </div>
<?php endif; ?>

<form method="POST" enctype="multipart/form-data" id="postForm">
    <input type="hidden" name="action" value="save">
    <input type="hidden" name="after_save" value="edit">
    <input type="hidden" name="id" value="<?php echo (int) ($editPost['id'] ?? 0); ?>">
    <input type="hidden" name="builder_json" id="builderJson">
    <input type="hidden" name="content" id="postContent">

    <div class="card" style="margin-bottom:14px">
        <div class="form-group">
            <label for="postTitle">Post Title *</label>
            <input type="text" name="title" id="postTitle" class="pbe-title-input" required
                   value="<?php echo htmlspecialchars($val('title')); ?>"
                   placeholder="e.g., Announcing Our New Initiative">
        </div>

        <details class="pbe-details" <?php echo $editPost ? '' : 'open'; ?>>
            <summary><i class="fas fa-sliders"></i> Post details: link, summary, category, featured image, publishing</summary>

            <div class="form-row">
                <div class="form-group col-6">
                    <label for="postSlug">URL Slug</label>
                    <input type="text" name="slug" id="postSlug" value="<?php echo htmlspecialchars($val('slug')); ?>" placeholder="auto-generated-from-title">
                    <small>Leave empty to create it from the title.</small>
                </div>
                <div class="form-group col-6">
                    <label for="postCategory">Category</label>
                    <input type="text" name="category" id="postCategory" list="categoryList"
                           value="<?php echo htmlspecialchars($val('category')); ?>" placeholder="e.g., News, Events, Impact">
                    <datalist id="categoryList">
                        <?php foreach ($categories as $cat): ?>
                            <option value="<?php echo htmlspecialchars($cat); ?>">
                        <?php endforeach; ?>
                    </datalist>
                </div>
            </div>

            <div class="form-group">
                <label for="postExcerpt">Excerpt</label>
                <textarea name="excerpt" id="postExcerpt" rows="2" placeholder="Brief summary for preview cards (optional)"><?php echo htmlspecialchars($val('excerpt')); ?></textarea>
                <small>Shown in blog listings and link previews (120-160 characters works best).</small>
            </div>

            <div class="form-row">
                <div class="form-group col-6">
                    <label for="postTags">Tags</label>
                    <input type="text" name="tags" id="postTags" value="<?php echo htmlspecialchars($val('tags')); ?>" placeholder="tag1, tag2, tag3">
                </div>
                <div class="form-group col-6">
                    <label for="postImage">Featured Image (page header)</label>
                    <input type="file" name="featured_image" id="postImage" accept="image/*">
                    <small>1200x630px recommended.<?php if (!empty($editPost['featured_image'])): ?> Leave empty to keep the current image.<?php endif; ?></small>
                    <?php if (!empty($editPost['featured_image'])): ?>
                        <img src="../uploads/blog/<?php echo htmlspecialchars((string) $editPost['featured_image']); ?>" alt=""
                             style="display:block;max-width:220px;margin-top:8px;border-radius:8px;border:1px solid #e5e7eb">
                    <?php endif; ?>
                </div>
            </div>

            <div class="form-row">
                <div class="form-group col-6">
                    <label for="postStatus">Status</label>
                    <select name="status" id="postStatus">
                        <?php foreach (['published' => 'Published', 'draft' => 'Draft', 'archived' => 'Archived'] as $value => $label): ?>
                            <option value="<?php echo $value; ?>" <?php echo ($editPost['status'] ?? 'draft') === $value ? 'selected' : ''; ?>><?php echo $label; ?></option>
                        <?php endforeach; ?>
                    </select>
                </div>
                <div class="form-group col-6">
                    <label for="postPublishedAt">Published Date &amp; Time</label>
                    <input type="datetime-local" name="published_at" id="postPublishedAt" value="<?php echo htmlspecialchars($publishedAt); ?>">
                </div>
            </div>
        </details>
    </div>

    <div class="pbe" id="pbEditor">
        <aside class="pbe-side">
            <div class="pbe-side-title"><i class="fas fa-shapes"></i> Widgets</div>
            <?php foreach ($widgetGroups as $groupName => $widgets): ?>
                <div class="pbe-widget-group"><?php echo $groupName; ?></div>
                <div class="pbe-widgets">
                    <?php foreach ($widgets as $type => [$icon, $label]): ?>
                        <button type="button" draggable="true" data-widget="<?php echo $type; ?>" title="Drag onto the page, or click to add">
                            <i class="fas <?php echo $icon; ?>"></i><?php echo $label; ?>
                        </button>
                    <?php endforeach; ?>
                </div>
            <?php endforeach; ?>
        </aside>

        <div class="pbe-main">
            <div class="pbe-bar">
                <div class="pbe-bar-group">
                    <button type="button" data-pb="undo" title="Undo (Ctrl+Z)"><i class="fas fa-rotate-left"></i></button>
                    <button type="button" data-pb="redo" title="Redo (Ctrl+Y)"><i class="fas fa-rotate-right"></i></button>
                </div>
                <div class="pbe-bar-group">
                    <button type="button" class="active" data-pb="device-desktop" title="Desktop"><i class="fas fa-desktop"></i></button>
                    <button type="button" data-pb="device-tablet" title="Tablet"><i class="fas fa-tablet-screen-button"></i></button>
                    <button type="button" data-pb="device-mobile" title="Phone"><i class="fas fa-mobile-screen"></i></button>
                </div>
                <div class="pbe-bar-group">
                    <button type="button" data-pb="preview" title="Preview without editing outlines (videos play)"><i class="fas fa-eye"></i> Preview</button>
                    <button type="button" data-pb="fullscreen" title="Full screen (Esc to leave)"><i class="fas fa-expand"></i></button>
                </div>
                <button type="submit" class="btn btn-primary btn-sm"><i class="fas fa-save"></i> Save</button>
            </div>

            <div class="pbe-stage">
                <div class="pbe-frame" id="pbFrame">
                    <div id="pbCanvas"></div>
                </div>
            </div>
        </div>

        <aside class="pbe-side pbe-props">
            <div class="pbe-side-title"><i class="fas fa-sliders"></i> <span id="pbPanelTitle">Page</span></div>
            <div id="pbPanel"></div>
        </aside>
    </div>

    <div class="pbe-save-bar">
        <a href="news-blog.php" class="btn"><i class="fas fa-times"></i> Close</a>
        <button type="submit" class="btn btn-primary"><i class="fas fa-save"></i> Save Post</button>
    </div>
</form>

<?php include __DIR__ . '/../layout/footer.php'; ?>
