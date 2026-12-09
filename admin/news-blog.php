<?php
require_once __DIR__ . '/../core/auth.php';
require_once __DIR__ . '/../core/permissions.php';
require_once __DIR__ . '/../core/helpers.php';
require_once __DIR__ . '/includes/admin-enhancements.php';
require_once __DIR__ . '/includes/blog-media.php';
requireLogin();
adminTrackActivity($conn);


$has_permission = false;
if (function_exists('hasPermission')) {
    if (hasPermission($conn, 'manage_news_blog')) {
        $has_permission = true;
    } elseif (hasPermission($conn, 'manage_content')) {
        $has_permission = true;
    }
} else {
    $has_permission = true;
}

if (!$has_permission) {
    die('<h2>Access Denied</h2><p>You don\'t have permission to manage blog posts. Please contact your administrator to assign the "manage_blog" or "manage_content" permission.</p>');
}

$page_title = 'Manage News & Blog';

// The post builder stores its layout next to the rendered HTML, and builder
// HTML can outgrow a TEXT column.
if (!adminColumnExists($conn, 'news_blog', 'builder_json')) {
    $conn->query("ALTER TABLE news_blog ADD COLUMN builder_json LONGTEXT NULL AFTER content");
}
$contentColumn = $conn->query("SHOW COLUMNS FROM news_blog LIKE 'content'");
$contentType = $contentColumn ? strtolower((string) ($contentColumn->fetch_assoc()['Type'] ?? '')) : '';
if (in_array($contentType, ['text', 'tinytext', 'mediumtext'], true)) {
    $conn->query("ALTER TABLE news_blog MODIFY content LONGTEXT NULL");
}

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $action = $_POST['action'] ?? '';
    
    if ($action === 'save') {
        $id = (int) ($_POST['id'] ?? 0);
        $title = clean($conn, $_POST['title']);
        $slug = clean($conn, $_POST['slug']);
        $excerpt = clean($conn, $_POST['excerpt'] ?? '');
        $content = $_POST['content'] ?? ''; // Keep HTML formatting
        $category = clean($conn, $_POST['category'] ?? '');
        $tags = clean($conn, $_POST['tags'] ?? '');
        $status = clean($conn, $_POST['status'] ?? 'published');
        $published_at = clean($conn, $_POST['published_at'] ?? '');
        $published_ts = strtotime($published_at);
        $published_at = date('Y-m-d H:i:s', $published_ts ?: time());

        // Layout from the post builder; only kept if it is valid JSON.
        $builder_json = (string) ($_POST['builder_json'] ?? '');
        if ($builder_json !== '' && !is_array(json_decode($builder_json, true))) {
            $builder_json = '';
        }
        $builder_json = $builder_json === '' ? null : $builder_json;
        
        // Auto-generate slug if empty
        if (empty($slug)) {
            $slug = generateSlug($title);
        } else {
            $slug = generateSlug($slug);
        }
        
        $featured_image = '';
        $image_error = '';

        // Handle featured image upload. A failed upload is reported instead of
        // being dropped silently; the rest of the post is still saved.
        $image_file = $_FILES['featured_image'] ?? null;
        if (is_array($image_file) && (int) ($image_file['error'] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_NO_FILE) {
            $image_kind = blogMediaKinds()['image'];
            $upload_result = uploadFile($image_file, 'blog', $image_kind['extensions'], blogMediaLimit('image'));
            if (!empty($upload_result['success'])) {
                $featured_image = $upload_result['filename'];
            } else {
                $image_error = (string) ($upload_result['message'] ?? 'The image could not be saved.');
            }
        }
        
        if ($id > 0) {
            // Update existing post
            $sql = "UPDATE news_blog SET title = ?, slug = ?, excerpt = ?, content = ?, builder_json = ?, category = ?, tags = ?, status = ?, published_at = ?";
            $params = [$title, $slug, $excerpt, $content, $builder_json, $category, $tags, $status, $published_at];
            $types = "sssssssss";
            
            if ($featured_image) {
                // Delete old image
                $stmt = $conn->prepare("SELECT featured_image FROM news_blog WHERE id = ?");
                $stmt->bind_param("i", $id);
                $stmt->execute();
                $old = $stmt->get_result()->fetch_assoc();
                if ($old && $old['featured_image']) {
                    deleteFile($old['featured_image'], 'blog');
                }
                
                $sql .= ", featured_image = ?";
                $params[] = $featured_image;
                $types .= "s";
            }
            
            $sql .= " WHERE id = ?";
            $params[] = $id;
            $types .= "i";
            
            $stmt = $conn->prepare($sql);
            $stmt->bind_param($types, ...$params);
            $stmt->execute();
            
            $saved_message = 'Post updated successfully';
        } else {
            // Insert new post
            $stmt = $conn->prepare("INSERT INTO news_blog (title, slug, excerpt, content, builder_json, featured_image, author_id, category, tags, status, published_at) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)");
            $stmt->bind_param("ssssssissss", $title, $slug, $excerpt, $content, $builder_json, $featured_image, $_SESSION['user_id'], $category, $tags, $status, $published_at);
            $stmt->execute();
            $id = (int) $conn->insert_id;
            $saved_message = 'Post created successfully';
        }

        if ($image_error !== '') {
            // The flash message is printed as HTML, so escape the upload error.
            setFlashMessage('error', $saved_message . ', but the featured image was not saved: '
                . htmlspecialchars($image_error, ENT_QUOTES, 'UTF-8') . ' Choose the image again and save.');
        } else {
            setFlashMessage('success', $saved_message);
        }
        
        // Stay in the designer so the admin can keep working on the post.
        // After a failed image upload, reopen the post so the image can be chosen again.
        $stay_in_editor = ($_POST['after_save'] ?? '') === 'edit' || $image_error !== '';
        header("Location: news-blog.php" . ($id > 0 && $stay_in_editor ? '?edit=' . $id : ''));
        exit();
    }
    
    if ($action === 'delete') {
        $id = intval($_POST['id']);
        
        // Get image before deleting
        $stmt = $conn->prepare("SELECT featured_image FROM news_blog WHERE id = ?");
        $stmt->bind_param("i", $id);
        $stmt->execute();
        $result = $stmt->get_result();
        $post = $result->fetch_assoc();
        
        if ($post && $post['featured_image']) {
            deleteFile($post['featured_image'], 'blog');
        }
        
        $stmt = $conn->prepare("DELETE FROM news_blog WHERE id = ?");
        $stmt->bind_param("i", $id);
        $stmt->execute();
        
        setFlashMessage('success', 'Post deleted successfully');
        header("Location: news-blog.php");
        exit();
    }
}

// Get all posts
$posts = [];
$result = $conn->query("SELECT n.*, u.name as author_name FROM news_blog n LEFT JOIN users u ON n.author_id = u.id ORDER BY n.published_at DESC, n.created_at DESC");
while ($row = $result->fetch_assoc()) {
    $posts[] = $row;
}

// Get categories for filter
$categories = [];
$result = $conn->query("SELECT DISTINCT category FROM news_blog WHERE category IS NOT NULL AND category != '' ORDER BY category");
while ($row = $result->fetch_assoc()) {
    $categories[] = $row['category'];
}

if (isset($_GET['new']) || isset($_GET['edit'])) {
    require __DIR__ . '/includes/news-blog-editor.php';
    exit();
}

include 'layout/header.php';
include 'layout/sidebar.php';
?>

<style>
.post-preview {
    display: flex;
    align-items: center;
    gap: 12px;
}

.post-thumb {
    width: 80px;
    height: 60px;
    object-fit: cover;
    border-radius: 6px;
    border: 2px solid #e5e7eb;
}

.post-placeholder {
    width: 80px;
    height: 60px;
    display: flex;
    align-items: center;
    justify-content: center;
    background: linear-gradient(135deg, #f3f4f6 0%, #e5e7eb 100%);
    border-radius: 6px;
    color: #9ca3af;
    font-size: 24px;
}

.category-badge {
    display: inline-block;
    padding: 4px 10px;
    border-radius: 12px;
    font-size: 11px;
    font-weight: 600;
    background: #e0e7ff;
    color: #3730a3;
}
</style>

<div class="content-header">
    <h2><i class="fas fa-newspaper" style="color: #3b82f6;"></i> Manage News & Blog</h2>
    <a class="btn btn-primary" href="news-blog.php?new=1">
        <i class="fas fa-plus"></i> Create Post
    </a>
</div>

<?php 
$flash = getFlashMessage();
if ($flash): 
?>
    <div class="alert alert-<?php echo $flash['type']; ?>">
        <i class="fas fa-<?php echo $flash['type'] === 'success' ? 'check-circle' : 'exclamation-circle'; ?>"></i>
        <?php echo $flash['message']; ?>
    </div>
<?php endif; ?>

<div class="card">
    <div class="table-responsive">
        <table class="data-table">
            <thead>
                <tr>
                    <th>Post</th>
                    <th width="120">Category</th>
                    <th width="120">Author</th>
                    <th width="100">Status</th>
                    <th width="80">Views</th>
                    <th width="120">Published</th>
                    <th width="200">Actions</th>
                </tr>
            </thead>
            <tbody>
                <?php if (empty($posts)): ?>
                    <tr>
                        <td colspan="7" style="text-align: center; padding: 40px; color: #6b7280;">
                            <i class="fas fa-inbox" style="font-size: 48px; color: #d1d5db; margin-bottom: 15px; display: block;"></i>
                            <strong>No posts found</strong><br>
                            <small>Create your first blog post to get started!</small>
                        </td>
                    </tr>
                <?php else: ?>
                    <?php foreach ($posts as $post): ?>
                    <tr>
                        <td>
                            <div class="post-preview">
                                <?php if ($post['featured_image']): ?>
                                    <img src="../uploads/blog/<?php echo htmlspecialchars($post['featured_image']); ?>" 
                                         alt="<?php echo htmlspecialchars($post['title']); ?>"
                                         class="post-thumb">
                                <?php else: ?>
                                    <div class="post-placeholder">
                                        <i class="fas fa-newspaper"></i>
                                    </div>
                                <?php endif; ?>
                                <div>
                                    <strong style="display: block; margin-bottom: 4px;"><?php echo htmlspecialchars($post['title']); ?></strong>
                                    <small style="color: #6b7280;">
                                        <i class="fas fa-link" style="font-size: 10px;"></i>
                                        <?php echo htmlspecialchars($post['slug']); ?>
                                    </small>
                                </div>
                            </div>
                        </td>
                        <td>
                            <?php if ($post['category']): ?>
                                <span class="category-badge"><?php echo htmlspecialchars($post['category']); ?></span>
                            <?php else: ?>
                                <span style="color: #d1d5db;"></span>
                            <?php endif; ?>
                        </td>
                        <td style="color: #6b7280;">
                            <i class="fas fa-user" style="font-size: 12px; margin-right: 4px;"></i>
                            <?php echo htmlspecialchars($post['author_name']); ?>
                        </td>
                        <td>
                            <span class="badge badge-<?php echo $post['status'] === 'published' ? 'success' : ($post['status'] === 'draft' ? 'warning' : 'secondary'); ?>">
                                <?php echo ucfirst($post['status']); ?>
                            </span>
                        </td>
                        <td style="text-align: center; color: #6b7280;">
                            <i class="fas fa-eye" style="font-size: 12px; margin-right: 4px;"></i>
                            <?php echo number_format($post['view_count']); ?>
                        </td>
                        <td style="color: #6b7280;">
                            <i class="fas fa-calendar" style="font-size: 12px; margin-right: 4px;"></i>
                            <?php echo date('M j, Y', strtotime($post['published_at'])); ?>
                        </td>
                        <td>
                            <div style="display: flex; gap: 5px;">
                                <a href="../blog-post.php?slug=<?php echo urlencode($post['slug']); ?>" 
                                   class="btn btn-sm" 
                                   target="_blank" 
                                   title="View Post">
                                    <i class="fas fa-eye"></i>
                                </a>
                                <a href="news-blog.php?edit=<?php echo (int) $post['id']; ?>"
                                   class="btn btn-sm btn-primary"
                                   title="Edit and design post">
                                    <i class="fas fa-edit"></i>
                                </a>
                                <button onclick="deletePost(<?php echo $post['id']; ?>, '<?php echo addslashes($post['title']); ?>')" 
                                        class="btn btn-sm btn-danger" 
                                        title="Delete Post">
                                    <i class="fas fa-trash-alt"></i>
                                </button>
                            </div>
                        </td>
                    </tr>
                    <?php endforeach; ?>
                <?php endif; ?>
            </tbody>
        </table>
    </div>
</div>

<script>
function deletePost(id, title) {
    if (confirm(`Are you sure you want to delete "${title}"?\n\nThis will also delete the featured image and cannot be undone.`)) {
        const form = document.createElement('form');
        form.method = 'POST';
        form.innerHTML = `
            <input type="hidden" name="action" value="delete">
            <input type="hidden" name="id" value="${id}">
        `;
        document.body.appendChild(form);
        form.submit();
    }
}
</script>

<?php include 'layout/footer.php'; ?>