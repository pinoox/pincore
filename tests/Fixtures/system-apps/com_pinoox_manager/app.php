<?php

return array (
  'package' => 'com_pinoox_manager',
  'enable' => true,
  'sys-app' => true,
  'name' => 'manager',
  'theme' => 'spark',
  'hidden' => true,
  'auth' => array (
    'mode' => 'jwt',
    'key' => 'manager_pinoox',
  ),
);
