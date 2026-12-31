<?php
/**
 * Create a savings goal.
 */
include("config/database.php");
require_once __DIR__ . '/config/savings.php';

Security::requireAuth();
$user_id = Security::getUserId();

$message = '';
$old = [
    'goal_name' => '',
    'target_amount' => '',
    'target_date' => date('Y-m-d', strtotime('+3 months')),
    'description' => '',
    'category' => 'Gadget',
    'icon' => 'piggy',
];

if (isset($_POST['create_goal'])) {
    Security::verifyCsrf();

    $rate = Security::checkRateLimit('create_goal', 20, 60);
    if (!$rate['allowed']) {
        $message = $rate['message'];
    } else {
        $old['goal_name'] = Security::sanitizeString($_POST['goal_name'] ?? '');
        $old['target_amount'] = trim((string) ($_POST['target_amount'] ?? ''));
        $old['target_date'] = (string) ($_POST['target_date'] ?? '');
        $old['description'] = Security::sanitizeString($_POST['description'] ?? '');
        $old['category'] = (string) ($_POST['category'] ?? '');
        $old['icon'] = (string) ($_POST['icon'] ?? '');

        $target = Security::validateAmount($old['target_amount']);
        $category = Savings::validateCategory($old['category']);
        $icon = Savings::validateIcon($old['icon']);
        $date = Security::validateDate($old['target_date']);
        $name_len = mb_strlen($old['goal_name']);

        if ($name_len < 2 || $name_len > 100) {
            $message = 'Goal name must be between 2 and 100 characters.';
        } elseif ($target === false || $target < 1) {
            $message = 'Enter a target amount of at least ₹1.';
        } elseif (!$category) {
            $message = 'Choose a valid goal category.';
        } elseif (!$icon) {
            $message = 'Choose a goal icon.';
        } elseif (!$date) {
            $message = 'Enter a valid target date.';
        } elseif ($date < date('Y-m-d')) {
            $message = 'The target date cannot be in the past.';
        } else {
            $goal_id = Security::insert($conn,
                "INSERT INTO savings_goals(user_id, goal_name, description, category, icon, target_amount, target_date)
                 VALUES (?, ?, ?, ?, ?, ?, ?)",
                [$user_id, $old['goal_name'], $old['description'], $category, $icon, $target, $date],
                "issssds");

            if ($goal_id) {
                header("Location: goal_details.php?id=" . (int) $goal_id . "&created=1");
                exit();
            }
            $message = 'Could not create the goal. Please try again.';
        }
    }
}

$icons = Savings::icons();
?>
<!DOCTYPE html>
<html lang="en">
<head>
<meta charset="UTF-8">
<meta name="viewport" content="width=device-width, initial-scale=1.0">
<title>New Savings Goal - Expense Tracker</title>
<link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.3/dist/css/bootstrap.min.css" rel="stylesheet">
<link href="assets/css/style.css" rel="stylesheet">
</head>
<body>

<?php $active = 'piggy'; $compact = false; include 'includes/nav.php'; ?>

<div class="container py-4" style="max-width: 860px;">

<div class="page-head">
  <div>
    <div class="eyebrow">Piggy Bank</div>
    <h1>Create a savings goal</h1>
    <div class="sub">Give your savings a purpose. The money stays locked until the goal is 100% funded.</div>
  </div>
  <a href="piggy_bank.php" class="btn btn-secondary">← Back</a>
</div>

<?php if ($message !== '') { ?>
<div class="alert alert-danger"><?php echo htmlspecialchars($message); ?></div>
<?php } ?>

<form method="POST" novalidate>
  <?php echo Security::csrfField(); ?>

  <div class="card mb-3">
    <div class="card-header"><h5 class="mb-0">Goal details</h5></div>
    <div class="card-body">
      <div class="mb-3">
        <label>Goal name</label>
        <input type="text" name="goal_name" class="form-control" maxlength="100" required
               placeholder="e.g. New phone" value="<?php echo htmlspecialchars($old['goal_name']); ?>">
      </div>

      <div class="row g-3">
        <div class="col-sm-6 mb-3">
          <label>Target amount (₹)</label>
          <input type="number" name="target_amount" class="form-control" step="0.01" min="1" max="99999999.99" required
                 placeholder="25000" value="<?php echo htmlspecialchars($old['target_amount']); ?>">
        </div>
        <div class="col-sm-6 mb-3">
          <label>Target date</label>
          <input type="date" name="target_date" class="form-control" required
                 min="<?php echo date('Y-m-d'); ?>" max="<?php echo date('Y-m-d', strtotime('+10 years')); ?>"
                 value="<?php echo htmlspecialchars($old['target_date']); ?>">
        </div>
      </div>

      <div class="mb-3">
        <label>Category</label>
        <select name="category" class="form-control" required>
          <?php foreach (Savings::categories() as $cat) { ?>
          <option value="<?php echo htmlspecialchars($cat); ?>"<?php echo $old['category'] === $cat ? ' selected' : ''; ?>>
            <?php echo htmlspecialchars($cat); ?>
          </option>
          <?php } ?>
        </select>
      </div>

      <div class="mb-0">
        <label>Note <span class="text-muted">(optional)</span></label>
        <textarea name="description" class="form-control" rows="3" maxlength="500"
                  placeholder="What is this goal for?"><?php echo htmlspecialchars($old['description']); ?></textarea>
      </div>
    </div>
  </div>

  <div class="card mb-3">
    <div class="card-header"><h5 class="mb-0">Goal icon</h5></div>
    <div class="card-body">
      <div class="icon-picker">
        <?php foreach ($icons as $key => $emoji) { ?>
        <label class="icon-choice">
          <input type="radio" name="icon" value="<?php echo htmlspecialchars($key); ?>"
                 <?php echo $old['icon'] === $key ? 'checked' : ''; ?>>
          <span class="ico"><?php echo $emoji; ?></span>
        </label>
        <?php } ?>
      </div>
    </div>
  </div>

  <div class="d-flex gap-2">
    <button type="submit" name="create_goal" class="btn btn-success">Create goal</button>
    <a href="piggy_bank.php" class="btn btn-secondary">Cancel</a>
  </div>
</form>

<div class="tabbar-spacer"></div>
</div>

<script src="https://cdn.jsdelivr.net/npm/bootstrap@5.3.3/dist/js/bootstrap.bundle.min.js"></script>
</body>
</html>
