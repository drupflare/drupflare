<?php

\defined('_JEXEC') or die();

use Joomla\CMS\Router\Route;

$cfwPanel = $this->panel;
$cfwScript = JPATH_ADMINISTRATOR . '/components/com_drupflare/owner-panel.js';
$cfwNext = Route::_('index.php?option=com_drupflare&view=screen&panel=' . $cfwPanel);
?>
<div class="cfw-admin">
	<div
		data-cfw-panel="<?php echo htmlspecialchars($cfwPanel, ENT_QUOTES); ?>"
		data-cfw-next="<?php echo htmlspecialchars($cfwNext, ENT_QUOTES); ?>"
		data-cfw-cms="joomla"
		data-cfw-button="btn btn-secondary"
		data-cfw-primary="btn btn-primary"
		data-cfw-danger="btn btn-danger"
		data-cfw-table="table table-striped"
	></div>
</div>
<?php if (is_file($cfwScript)): ?>
<script><?php echo file_get_contents($cfwScript); ?></script>
<?php endif; ?>
