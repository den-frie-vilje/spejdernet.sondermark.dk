<?php

// Id and namespace as Den Frie Vilje's other HumHub modules name theirs
// (den-frie-vilje/dk.denfrievilje.humhub-resources config.php). HumHub puts
// these rules before the ones the REST module adds on each request
// (humhub/components/ModuleManager.php, register: addRules(..., false)).
return [
    'id' => 'site-setup',
    'class' => 'denfrievilje\modules\sitesetup\Module',
    'namespace' => 'denfrievilje\modules\sitesetup',
    'urlManagerRules' => [
        ['pattern' => 'api/v1/site-setup', 'route' => 'site-setup/setup/index', 'verb' => ['GET', 'HEAD']],
        ['pattern' => 'api/v1/site-setup/space/<id:\d+>', 'route' => 'site-setup/setup/space', 'verb' => ['GET', 'HEAD']],
        ['pattern' => 'api/v1/site-setup/group/<id:\d+>', 'route' => 'site-setup/setup/group', 'verb' => ['GET', 'HEAD']],
    ],
];
