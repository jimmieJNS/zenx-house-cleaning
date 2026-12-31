<?php
if (!defined('IS_ADMIN_FLAG')) { die('Illegal Access'); }
if (!defined('FILENAME_ZENX_HOUSE_CLEANER')) { define('FILENAME_ZENX_HOUSE_CLEANER', 'zenx_house_cleaner'); }

// Zen Cart's admin filter strips commas and other punctuation from form
// values. Leave this page's two text forms alone; the page checks and
// escapes every value itself.
if (class_exists('AdminRequestSanitizer')) {
    AdminRequestSanitizer::getInstance()->addComplexSanitization([
        'set' => ['sanitizerType' => 'NULL_ACTION', 'method' => 'post', 'pages' => ['zenx_house_cleaner']],
        'rule' => ['sanitizerType' => 'NULL_ACTION', 'method' => 'post', 'pages' => ['zenx_house_cleaner']],
    ]);
}
