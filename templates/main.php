<?php
declare(strict_types=1);
/**
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
use OCP\IURLGenerator;
use OCP\Server;
use OCP\Util;

/** @var array $_ */
$url = Server::get(IURLGenerator::class);
$base = $url->linkToRoute('timeguardian.page.index');
$manifest = $url->linkToRoute('timeguardian.page.manifest');
$icon = $url->imagePath('timeguardian', 'icon-192.png');
$apple = $url->imagePath('timeguardian', 'apple-touch-icon.png');
$jsqr = $url->linkTo('timeguardian', 'js/vendor/jsqr.js');

Util::addScript('timeguardian', 'tg-boot');
Util::addStyle('timeguardian', 'tg-common');
Util::addStyle('timeguardian', 'tg-main');
Util::addStyle('timeguardian', 'tg-bridge');
Util::addStyle('timeguardian', 'tg-coverage');
Util::addStyle('timeguardian', 'tg-elastic');
Util::addStyle('timeguardian', 'tg-lifeclock');
Util::addStyle('timeguardian', 'tg-detective');
Util::addStyle('timeguardian', 'tg-headroom');
Util::addScript('timeguardian', 'vendor/qrcode');
Util::addScript('timeguardian', 'tg-core');
Util::addScript('timeguardian', 'tg-i18n');
Util::addScript('timeguardian', 'tg-api');
Util::addScript('timeguardian', 'tg-ui');
Util::addScript('timeguardian', 'tg-app');
Util::addScript('timeguardian', 'tg-install');
Util::addScript('timeguardian', 'tg-charts');
Util::addScript('timeguardian', 'tg-qr');
Util::addScript('timeguardian', 'tg-scanner');
Util::addScript('timeguardian', 'tg-main');
Util::addScript('timeguardian', 'tg-views-time');
Util::addScript('timeguardian', 'tg-views-people');
Util::addScript('timeguardian', 'tg-bridge');
Util::addScript('timeguardian', 'tg-coverage');
Util::addScript('timeguardian', 'tg-elastic');
Util::addScript('timeguardian', 'tg-lifeclock');
Util::addScript('timeguardian', 'tg-detective');
Util::addScript('timeguardian', 'tg-headroom');
Util::addScript('timeguardian', 'tg-home');
Util::addScript('timeguardian', 'tg-views-misc');
?>
<div id="tg-root" data-page="main" data-base="<?php p(rtrim($base, '/')); ?>" data-icon="<?php p($icon); ?>" data-apple="<?php p($apple); ?>" data-manifest="<?php p($manifest); ?>" data-jsqr="<?php p($jsqr); ?>">
	<noscript><p>TimeGuardian needs JavaScript.</p></noscript>
</div>
