<?php
/**
 * @package     Joomla.Plugin
 * @subpackage  Sampledata.fakecontacts
 * @copyright   (C) 2026 Brian Teeman
 * @license     GNU General Public License version 2 or later
 */

\defined('_JEXEC') or die;

use Joomla\CMS\Extension\PluginInterface;
use Joomla\CMS\Factory;
use Joomla\CMS\Plugin\PluginHelper;
use Joomla\Database\DatabaseInterface;
use Joomla\DI\Container;
use Joomla\DI\ServiceProviderInterface;
use Teeman\Plugin\SampleData\FakeContacts\Extension\FakeContacts;

return new class () implements ServiceProviderInterface {
    public function register(Container $container): void
    {
        $container->set(
            PluginInterface::class,
            $container->lazy(FakeContacts::class, function (Container $container) {
                $plugin = new FakeContacts(
                    (array) PluginHelper::getPlugin('sampledata', 'fakecontacts')
                );
                $plugin->setApplication(Factory::getApplication());
                $plugin->setDatabase($container->get(DatabaseInterface::class));

                return $plugin;
            })
        );
    }
};
