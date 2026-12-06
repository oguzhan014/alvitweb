<?php
require_once __DIR__ . '/layout.php';
$pages = getPages();
$message = '';

$PAGE_TYPES = [
    'text'         => 'Düz metin',
    'about'        => 'Hakkımızda (fabrika görseli + rakamlar)',
    'vision'       => 'Vizyon & Misyon (kartlar + değerler)',
    'certificates' => 'Kalite belgeleri galerisi',
    'documents'    => 'Dosya listesi (raporlar, kılavuzlar)',
    'videos'       => 'Video listesi',
];

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $post = cleanPostText($_POST);
    $id = $post['id'] ?? null;
    $title = trim($post['title'] ?? '');
    $content = $post['content'] ?? '';
    $type = isset($PAGE_TYPES[$post['type'] ?? '']) ? $post['type'] : 'text';
    // Slug elle verilmezse başlıktan üretilir; mevcut sayfalarda korunur
    $slugInput = trim($post['slug'] ?? '');

    if ($id) {
        $mevcut = null;
        foreach ($pages as $p) { if ($p['id'] == $id) { $mevcut = $p; break; } }
        if (!$mevcut) adminRedirect('/admin/pages', 'notfound');

        $slug = $slugInput !== '' ? slugify($slugInput) : $mevcut['slug'];
        // pages.slug UNIQUE; cakisma olursa 500 yerine -2 ekli slug olusur
        $slug = dbTekilSlug('pages', $slug, $id);
        dbGuncelle('pages', [
            'title'   => $title,
            'slug'    => $slug,
            'content' => $content,
            'type'    => $type,
        ], ['id' => $id]);
        adminRedirect('/admin/pages/edit/' . (int)$id, 'updated');
    } else {
        $slug = slugify($slugInput !== '' ? $slugInput : $title);
        if ($slug === '') $slug = 'sayfa';
        $newId = dbEkle('pages', [
            'title'      => $title,
            'slug'       => dbTekilSlug('pages', $slug),
            'content'    => $content,
            'type'       => $type,
            'sort_order' => dbSiraSonu('pages'),
        ]);
        adminRedirect('/admin/pages/edit/' . (int)$newId, 'added');
    }
}

$message = adminFlash([
    'added'   => 'Sayfa eklendi.',
    'updated' => 'Sayfa güncellendi.',
]);

$action = 'list';
$editPage = null;
if (strpos($adminUri, '/pages/add') !== false) {
    $action = 'form';
} elseif (preg_match('#/pages/edit/(\d+)$#', $adminUri, $m)) {
    $action = 'form';
    $editPage = getPageBySlug('') ?: null;
    foreach ($pages as $p) {
        if ($p['id'] == (int)$m[1]) { $editPage = $p; break; }
    }
}

adminHeader('Sayfalar');

if ($action === 'form'):
?>

<div class="admin-topbar">
  <h1><?= $editPage ? 'Sayfa Düzenle' : 'Yeni Sayfa' ?></h1>
  <div class="admin-topbar-actions">
    <?php if ($editPage): ?>
    <a href="/sayfa/<?= e($editPage['slug']) ?>" target="_blank" class="btn-admin btn-admin-info">Sayfayı Gör</a>
    <?php endif; ?>
    <a href="/admin/pages" class="btn-admin btn-admin-info">&larr; Geri</a>
  </div>
</div>

<?php if ($message): ?>
<div class="alert alert-success"><?= e($message) ?></div>
<?php endif; ?>

<div class="admin-card">
  <form method="POST">
    <?= csrfField() ?>
    <?php if ($editPage): ?>
    <input type="hidden" name="id" value="<?= $editPage['id'] ?>">
    <?php endif; ?>

    <div class="form-row">
      <div class="form-group">
        <label>Sayfa Başlığı *</label>
        <input type="text" name="title" class="form-control" value="<?= e($editPage['title'] ?? '') ?>" required>
      </div>
      <div class="form-group">
        <label>Adres (slug)</label>
        <input type="text" name="slug" class="form-control" value="<?= e($editPage['slug'] ?? '') ?>"
               placeholder="boş bırakırsanız başlıktan üretilir">
      </div>
    </div>

    <div class="form-group">
      <label>Sayfa Tipi</label>
      <select name="type" class="form-control">
        <?php foreach ($PAGE_TYPES as $key => $label): ?>
        <option value="<?= e($key) ?>" <?= ($editPage['type'] ?? 'text') === $key ? 'selected' : '' ?>>
          <?= e($label) ?>
        </option>
        <?php endforeach; ?>
      </select>
      <p class="form-hint" style="margin-top:8px;">
        Dosya listesi ve video sayfalarının içeriği
        <a href="/admin/files">Kurumsal Dosyalar</a> bölümünden yönetilir.
        Belge galerisi için <a href="/admin/certificates">Kalite Belgeleri</a> bölümünü kullanın.
      </p>
    </div>

    <div class="form-group">
      <label>İçerik / Giriş metni (HTML destekli)</label>
      <textarea name="content" class="form-control" style="height:260px;"><?= e($editPage['content'] ?? '') ?></textarea>
    </div>
    <button type="submit" class="btn-admin btn-admin-success">
      <?= $editPage ? 'Güncelle' : 'Sayfa Ekle' ?>
    </button>
  </form>
</div>

<?php else: ?>

<div class="admin-topbar">
  <h1>Sayfalar</h1>
  <a href="/admin/pages/add" class="btn-admin btn-admin-primary">+ Yeni Sayfa</a>
</div>

<?php if ($message): ?>
<div class="alert alert-success"><?= e($message) ?></div>
<?php endif; ?>

<div class="admin-card">
  <table class="admin-table">
    <thead>
      <tr><th>Sayfa Adı</th><th>Tip</th><th>URL</th><th>İşlem</th></tr>
    </thead>
    <tbody>
      <?php foreach ($pages as $p): ?>
      <tr>
        <td><strong><?= e($p['title']) ?></strong></td>
        <td><?= e($PAGE_TYPES[$p['type'] ?? 'text'] ?? 'Düz metin') ?></td>
        <td><a href="/sayfa/<?= e($p['slug']) ?>" target="_blank">/sayfa/<?= e($p['slug']) ?></a></td>
        <td>
          <a href="/admin/pages/edit/<?= $p['id'] ?>" class="btn-admin btn-admin-info btn-admin-sm">Düzenle</a>
        </td>
      </tr>
      <?php endforeach; ?>
    </tbody>
  </table>
</div>

<?php endif; ?>

<?php adminFooter(); ?>
