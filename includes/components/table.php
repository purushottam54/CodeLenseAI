<?php
/**
 * Table component.
 *
 * @param array  $columns  Array of column headers (strings)
 * @param array  $rows     Array of row arrays (each row = array of cell values)
 * @param string $class    Extra CSS
 * @param string $empty    Message when rows is empty
 */
$columns = $columns ?? [];
$rows    = $rows ?? [];
$class   = $class ?? '';
$empty   = $empty ?? 'No data to display.';
?>

<div class="neu-table-wrap <?= e($class) ?>">
  <table class="neu-table">
    <?php if ($columns): ?>
    <thead>
      <tr>
        <?php foreach ($columns as $col): ?>
          <th><?= e($col) ?></th>
        <?php endforeach; ?>
      </tr>
    </thead>
    <?php endif; ?>
    <tbody>
      <?php if (empty($rows)): ?>
        <tr>
          <td colspan="<?= count($columns) ?>" style="text-align: center; color: var(--fg-muted); padding: 2rem;">
            <?= e($empty) ?>
          </td>
        </tr>
      <?php else: ?>
        <?php foreach ($rows as $row): ?>
          <tr>
            <?php foreach ($row as $cell): ?>
              <td><?= e($cell) ?></td>
            <?php endforeach; ?>
          </tr>
        <?php endforeach; ?>
      <?php endif; ?>
    </tbody>
  </table>
</div>
