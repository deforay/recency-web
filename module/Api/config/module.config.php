<?php

return array(
     'router' => array(
          'routes' => array(
               'api-password' => array(
                    'type'  => 'segment',
                    'options' => array(
                         'route'  => '/api/update-password[/:id]',
                         'constraints' => array(
                              'id'   => '[0-9]+',
                         ),
                         'defaults' => array(
                              'controller' => 'Api\Controller\UpdatePasswordController',
                         ),
                    ),
               ),
          ),
     ),
     'view_manager' => array(
          'strategies' => array(
               'ViewJsonStrategy',
          ),
     ),
);
