<?php
require_once __DIR__ . '/includes/functions.php';
require_once __DIR__ . '/includes/auth.php';
require_once __DIR__ . '/includes/harvester.php'; // assign_next_seed_group()
require_login();
ensure_seed_urls_first_failed_at_column();

$subjects = get_subjects();
$errors = [];

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $action = $_POST['action'] ?? '';
    if ($action === 'add') {
        $url = trim($_POST['url'] ?? '');
        $subjectSlug = trim($_POST['subject_slug'] ?? '') ?: null;
        if (!filter_var($url, FILTER_VALIDATE_URL)) {
            $errors[] = 'Enter a valid hub/listing page URL.';
        } else {
            $host = parse_url($url, PHP_URL_HOST);
            $stmt = db()->prepare('INSERT IGNORE INTO seed_urls (url, host, subject_slug) VALUES (?, ?, ?)');
            $stmt->execute([$url, $host, $subjectSlug]);
            // Admin-added seeds start active=1 immediately (unlike a
            // discovered one awaiting review), so it needs a crawl-slot
            // group right away too.
            if ($stmt->rowCount() > 0) {
                assign_next_seed_group((int) db()->lastInsertId());
            }
        }
    } elseif ($action === 'approve') {
        $id = (int)($_POST['id'] ?? 0);
        db()->prepare('UPDATE seed_urls SET active = 1, discovered = 0 WHERE id = ?')->execute([$id]);
        assign_next_seed_group($id);
    } elseif ($action === 'approve_bulk') {
        // Only ids that are ACTUALLY still pending review get touched --
        // guards against a stale checkbox state re-approving something
        // already handled (e.g. two admin tabs open at once), same
        // "trust the DB, not the form" caution as the rest of this file.
        $ids = array_filter(array_map('intval', (array) ($_POST['ids'] ?? [])));
        if ($ids) {
            $placeholders = implode(',', array_fill(0, count($ids), '?'));
            $stmt = db()->prepare("SELECT id FROM seed_urls WHERE id IN ({$placeholders}) AND discovered = 1 AND active = 0");
            $stmt->execute($ids);
            foreach ($stmt->fetchAll(PDO::FETCH_COLUMN) as $pendingId) {
                db()->prepare('UPDATE seed_urls SET active = 1, discovered = 0 WHERE id = ?')->execute([(int) $pendingId]);
                assign_next_seed_group((int) $pendingId);
            }
        }
    } elseif ($action === 'approve_all') {
        // Snapshot the id list first rather than a single blanket UPDATE --
        // assign_next_seed_group() has to run once per row (it's a
        // round-robin cursor increment, not something a set-based UPDATE
        // can do), and re-querying "still pending" after each iteration
        // would be needless extra work when the initial pending list
        // added seconds ago is already the right size to loop.
        $ids = db()->query('SELECT id FROM seed_urls WHERE discovered = 1 AND active = 0')->fetchAll(PDO::FETCH_COLUMN);
        foreach ($ids as $pendingId) {
            db()->prepare('UPDATE seed_urls SET active = 1, discovered = 0 WHERE id = ?')->execute([(int) $pendingId]);
            assign_next_seed_group((int) $pendingId);
        }
    } elseif ($action === 'toggle') {
        $id = (int)($_POST['id'] ?? 0);
        $current = db()->prepare('SELECT active FROM seed_urls WHERE id = ?');
        $current->execute([$id]);
        $wasActive = (bool) $current->fetchColumn();
        // Reset the failure counter on re-enable so a manual retry gets a
        // fresh run at SEED_FAILURE_THRESHOLD rather than disabling itself
        // again on the very next failure. Also clears block_cycles/
        // permanently_disabled — a manual re-enable is an explicit "give it
        // another chance" that should override the automatic permanent-disable,
        // same as it already overrides the automatic 24h-cooldown wait.
        if ($wasActive) {
            db()->prepare('UPDATE seed_urls SET active = 0 WHERE id = ?')->execute([$id]);
        } else {
            db()->prepare('UPDATE seed_urls SET active = 1, failed_fetches = 0, first_failed_at = NULL, block_cycles = 0, permanently_disabled = 0 WHERE id = ?')->execute([$id]);
        }
    } elseif ($action === 'delete') {
        $id = (int)($_POST['id'] ?? 0);
        db()->prepare('DELETE FROM seed_urls WHERE id = ?')->execute([$id]);
    }
}

$pending = db()->query("SELECT * FROM seed_urls WHERE discovered = 1 AND active = 0 ORDER BY added_at DESC")->fetchAll();
$allOther = db()->query("SELECT * FROM seed_urls WHERE NOT (discovered = 1 AND active = 0) ORDER BY added_at DESC")->fetchAll();

// Split the (potentially huge) non-pending list into groups so the page
// stays short and "Pending review" never ends up buried a few hundred
// rows down -- each group is its own <details>, collapsed by default
// except "Active", so the page opens short no matter how many seeds exist.
$activeSeeds = $disabledSeeds = $permDisabledSeeds = [];
foreach ($allOther as $s) {
    if ($s['permanently_disabled']) {
        $permDisabledSeeds[] = $s;
    } elseif (!$s['active']) {
        $disabledSeeds[] = $s;
    } else {
        $activeSeeds[] = $s;
    }
}

$pageTitle = 'Seed URLs';
require __DIR__ . '/includes/header.php';
?>

<h1>Seed URLs</h1>
<p class="muted">
  Hub / listing pages the crawler starts from (e.g. an arXiv category listing,
  a topic RSS feed, a search results page). It follows outbound links one hop
  and only touches pages <code>robots.txt</code> allows, rate-limited per host.
</p>

<?php foreach ($errors as $e): ?><p class="error"><?= h($e) ?></p><?php endforeach; ?>

<?php
  // Capped render -- confirmed on production (2026-12-20): with 1,861
  // pending seeds, rendering every row made the approve/reject controls
  // (previously only at the BOTTOM of the whole list) unreachable without
  // scrolling through nearly 2,000 rows first. "Approve all pending" still
  // acts on the full DB count regardless of this cap (its query re-selects
  // from seed_urls directly, not from what's rendered here) -- only the
  // per-row approve/reject and "Approve selected" checkboxes are limited
  // to what's shown.
  $pendingCap = 150;
  $pendingShown = array_slice($pending, 0, $pendingCap);
  $pendingHiddenCount = count($pending) - count($pendingShown);
?>
<?php if ($pending): ?>
  <h2>Pending review (<?= count($pending) ?>)</h2>
  <p class="muted">
    Proposed automatically by the source-discovery crawler — not crawled until you approve.
    See <a href="/credits.php">Credits</a> for how discovery works.
  </p>

  <!-- Declared here, referenced by each checkbox's form="" attribute below --
       lets the checkboxes live inside the same table cell as the per-row
       approve/reject forms without illegally nesting <form> elements. -->
  <form id="bulk-approve-form" method="post" onsubmit="return confirm('Approve every checked seed?');"></form>

  <!-- Bulk actions moved ABOVE the table on purpose -- this is the fix for
       "can't scroll to approve": with hundreds/thousands of pending rows,
       burying the only approve-everything button at the bottom made it
       practically unreachable. -->
  <p class="inline-form">
    <input type="hidden" name="action" value="approve_bulk" form="bulk-approve-form">
    <button type="submit" form="bulk-approve-form">Approve selected</button>
    <form method="post" class="inline-form" onsubmit="return confirm('Approve all <?= count($pending) ?> pending seeds?');">
      <input type="hidden" name="action" value="approve_all">
      <button type="submit"><strong>Approve all <?= count($pending) ?> pending</strong></button>
    </form>
    <label><input type="checkbox" id="pending-select-all"> Select all shown</label>
  </p>

  <div class="seed-group-scroll">
    <table class="seed-table">
      <thead><tr>
        <th></th>
        <th>URL</th><th>Discovered via</th><th>Proposed</th><th></th>
      </tr></thead>
      <tbody>
        <?php foreach ($pendingShown as $s): ?>
          <tr>
            <td><input type="checkbox" class="pending-checkbox" name="ids[]" value="<?= (int)$s['id'] ?>" form="bulk-approve-form"></td>
            <td><a href="<?= h($s['url']) ?>" target="_blank" rel="noopener noreferrer"><?= h($s['url']) ?></a></td>
            <td><?= h($s['discovery_source']) ?></td>
            <td><?= h(substr($s['added_at'], 0, 10)) ?></td>
            <td>
              <form method="post" class="inline-form">
                <input type="hidden" name="id" value="<?= (int)$s['id'] ?>">
                <input type="hidden" name="action" value="approve">
                <button type="submit" class="link-button">approve</button>
              </form>
              <form method="post" class="inline-form" onsubmit="return confirm('Reject this proposed seed?');">
                <input type="hidden" name="id" value="<?= (int)$s['id'] ?>">
                <input type="hidden" name="action" value="delete">
                <button type="submit" class="link-button">reject</button>
              </form>
            </td>
          </tr>
        <?php endforeach; ?>
      </tbody>
    </table>
  </div>
  <?php if ($pendingHiddenCount > 0): ?>
    <p class="muted">+<?= number_format($pendingHiddenCount) ?> more pending not shown here — use "Approve all pending" above to approve everything regardless.</p>
  <?php endif; ?>
  <script>
    document.getElementById('pending-select-all')?.addEventListener('change', function () {
      document.querySelectorAll('.pending-checkbox').forEach(function (cb) { cb.checked = this.checked; }, this);
    });
  </script>
<?php endif; ?>

<h2>Add a seed manually</h2>
<form method="post" class="item-form">
  <input type="hidden" name="action" value="add">
  <label>Hub / listing page URL
    <input type="url" name="url" required placeholder="https://arxiv.org/list/cs.AI/recent">
  </label>
  <label>Subject <span class="muted">(optional — leave blank for a general-purpose source)</span>
    <select name="subject_slug">
      <option value="">— none —</option>
      <?php foreach ($subjects as $slug => $def): ?>
        <option value="<?= h($slug) ?>"><?= h($def['label']) ?></option>
      <?php endforeach; ?>
    </select>
  </label>
  <button type="submit">Add seed</button>
</form>

<?php
function render_seed_group_table(array $seeds): void {
    ?>
    <table class="seed-table">
      <thead><tr><th>URL</th><th>Subject</th><th>Active</th><th>Last crawled</th><th>Successful fetches</th><th>Failed fetches</th><th>Block cycles</th><th></th></tr></thead>
      <tbody>
        <?php foreach ($seeds as $s): ?>
          <tr>
            <td><a href="<?= h($s['url']) ?>" target="_blank" rel="noopener noreferrer"><?= h($s['url']) ?></a></td>
            <td><?= h(subject_label($s['subject_slug'])) ?></td>
            <td><?= $s['active'] ? 'yes' : 'no' ?></td>
            <td><?= h($s['last_crawled_at'] ?? 'never') ?></td>
            <td><?= (int)$s['successful_fetches'] ?></td>
            <td>
              <?= (int)$s['failed_fetches'] ?><?= (int)$s['failed_fetches'] >= 3 && !$s['active'] ? ' — auto-disabled' : '' ?>
              <?php if ($s['first_failed_at'] && $s['active']): ?>
                <span class="muted">(failing <?= round((time() - strtotime($s['first_failed_at'])) / 86400, 1) ?>/<?= SEED_FAILURE_MIN_DAYS ?> days)</span>
              <?php endif; ?>
            </td>
            <td>
              <?php if ($s['permanently_disabled']): ?>
                <strong><?= (int)$s['block_cycles'] ?>/7 — permanently disabled</strong>
              <?php elseif ((int)$s['block_cycles'] > 0): ?>
                <?= (int)$s['block_cycles'] ?>/7
              <?php else: ?>
                —
              <?php endif; ?>
            </td>
            <td>
              <form method="post" class="inline-form">
                <input type="hidden" name="id" value="<?= (int)$s['id'] ?>">
                <input type="hidden" name="action" value="toggle">
                <button type="submit" class="link-button"><?= $s['active'] ? 'disable' : 'enable' ?></button>
              </form>
              <form method="post" class="inline-form" onsubmit="return confirm('Delete this seed?');">
                <input type="hidden" name="id" value="<?= (int)$s['id'] ?>">
                <input type="hidden" name="action" value="delete">
                <button type="submit" class="link-button">delete</button>
              </form>
            </td>
          </tr>
        <?php endforeach; ?>
        <?php if (!$seeds): ?>
          <tr><td colspan="8" class="muted">None.</td></tr>
        <?php endif; ?>
      </tbody>
    </table>
    <?php
}
?>

<h2>Active &amp; disabled seeds</h2>

<details class="seed-group" open>
  <summary><strong>Active (<?= count($activeSeeds) ?>)</strong></summary>
  <?php render_seed_group_table($activeSeeds); ?>
</details>

<details class="seed-group">
  <summary><strong>Disabled, not yet permanent (<?= count($disabledSeeds) ?>)</strong></summary>
  <?php render_seed_group_table($disabledSeeds); ?>
</details>

<details class="seed-group">
  <summary><strong>Permanently disabled (<?= count($permDisabledSeeds) ?>)</strong></summary>
  <?php render_seed_group_table($permDisabledSeeds); ?>
</details>

<?php require __DIR__ . '/includes/footer.php'; ?>
