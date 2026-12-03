<?php
$config = require base_path('vendor/darkaonline/l5-swagger/config/l5-swagger.php');
$config['documentations']['default']['api']['title'] = 'Butaca · availability-service';
$config['documentations']['default']['routes']['api'] = 'api/docs';
$config['documentations']['default']['paths']['annotations'] = [base_path('app/OpenApi')];
$config['defaults']['scanOptions']['open_api_spec_version'] = '3.1.0';
$config['defaults']['scanOptions']['mode'] = 'classic';
return $config;
