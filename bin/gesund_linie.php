<?php
/* Angaben fuer den Healthcheck (bin/healthcheck, gesund.php). */
return array(
    'name' => 'Marstek Venus E',
    'bibliothek' => 'html/marstek_lib.php',
    'lage' => 'marstek_gesund_lage',
    'takt' => array('cron.01min'),
    'konfig' => array('marstek.json' => '.backup.json'),
    'vorher' => function () { $GLOBALS['marstek_nur_lesen'] = true; },
);
