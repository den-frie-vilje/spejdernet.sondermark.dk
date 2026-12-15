<?php

// Id and namespace as Den Frie Vilje's other HumHub modules name theirs
// (den-frie-vilje/dk.denfrievilje.humhub-resources config.php). HumHub puts
// these rules before the ones the REST module adds on each request
// (humhub/components/ModuleManager.php, register: addRules(..., false)).
return [
    'id' => 'site-setup-advisor',
    'class' => 'denfrievilje\modules\sitesetupadvisor\Module',
    'namespace' => 'denfrievilje\modules\sitesetupadvisor',
    'urlManagerRules' => [
        ['pattern' => 'api/v1/site-setup-advisor', 'route' => 'site-setup-advisor/setup/index', 'verb' => ['GET', 'HEAD']],
        ['pattern' => 'api/v1/site-setup-advisor/space/<id:\d+>', 'route' => 'site-setup-advisor/setup/space', 'verb' => ['GET', 'HEAD']],
        ['pattern' => 'api/v1/site-setup-advisor/group/<id:\d+>', 'route' => 'site-setup-advisor/setup/group', 'verb' => ['GET', 'HEAD']],
    ],
];
