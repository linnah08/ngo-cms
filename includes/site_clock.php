<?php
/**
 * The site's clock: Bulgarian time, whatever the server's PHP is set to.
 *
 * Hosting often runs PHP on UTC and the database on local time. Times written by
 * one and compared by the other were then two or three hours apart.
 * Loaded by config.php and by admin/includes/db.php, which also tells the
 * database connection the same time.
 */
date_default_timezone_set('Europe/Sofia');
