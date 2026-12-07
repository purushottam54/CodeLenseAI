  <!-- Core app JS -->
  <script src="<?= asset('js/app.js') ?>"></script>
  <script src="<?= asset('js/api.js') ?>"></script>

  <?php // Page-specific scripts (passed as $scriptsExtra)
  if (!empty($scriptsExtra)) echo $scriptsExtra;
  ?>
</body>
</html>
