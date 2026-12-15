<?php

declare(strict_types=1);

namespace Alma\Sylius\DependencyInjection;

use Sylius\Bundle\CoreBundle\DependencyInjection\PrependDoctrineMigrationsTrait;
use Sylius\Bundle\ResourceBundle\DependencyInjection\Extension\AbstractResourceExtension;
use Symfony\Component\Config\FileLocator;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\DependencyInjection\Extension\PrependExtensionInterface;
use Symfony\Component\DependencyInjection\Loader\YamlFileLoader;
use Symfony\Component\Finder\Finder;
use Symfony\Component\Yaml\Yaml;

final class AlmaSyliusExtension extends AbstractResourceExtension implements PrependExtensionInterface
{
    use PrependDoctrineMigrationsTrait;

    public function load(array $configs, ContainerBuilder $container): void
    {
        $config = $this->processConfiguration(new Configuration(), $configs);
        $container->setParameter('alma_sylius.admin_firewall_context', $config['admin_firewall_context']);

        $loader = new YamlFileLoader($container, new FileLocator(__DIR__ . '/../../config'));
        $loader->load('services.yaml');

        /** @var array<string, class-string> $bundles */
        $bundles = $container->getParameter('kernel.bundles');
        if (isset($bundles['SyliusRefundPlugin'])) {
            $loader->load('services/refund_plugin.yaml');
        }
    }

    public function prepend(ContainerBuilder $container): void
    {
        $this->prependDoctrineMigrations($container);

        $container->prependExtensionConfig('doctrine', [
            'orm' => [
                'mappings' => [
                    'AlmaSyliusPlugin' => [
                        'type' => 'attribute',
                        'dir' => 'src/Entity',
                        'prefix' => 'Alma\\Sylius\\Entity',
                        'is_bundle' => true,
                        'alias' => 'AlmaSylius',
                    ],
                ],
            ],
        ]);

        $container->prependExtensionConfig('framework', [
            'translator' => [
                'paths' => [\dirname(__DIR__, 2) . '/translations'],
            ],
        ]);

        $container->prependExtensionConfig('sylius_twig_hooks', [
            'hooks' => [
                'sylius_shop.shared.form.select_payment.payment.choice.alma.details' => [
                    'fee_plans' => [
                        'template' => '@AlmaSyliusPlugin/Shop/checkout/fee_plans.html.twig',
                        'priority' => 0,
                    ],
                ],
            ],
        ]);

        $hooksDir = \dirname(__DIR__, 2) . '/config/twig_hooks';
        if (is_dir($hooksDir)) {
            foreach (Finder::create()->files()->in($hooksDir)->name('*.yaml') as $file) {
                $parsed = Yaml::parseFile($file->getPathname());
                if (isset($parsed['sylius_twig_hooks'])) {
                    $container->prependExtensionConfig('sylius_twig_hooks', $parsed['sylius_twig_hooks']);
                }
            }
        }
    }

    protected function getMigrationsNamespace(): string
    {
        return 'Alma\\Sylius\\Migrations';
    }

    protected function getMigrationsDirectory(): string
    {
        return '@AlmaSyliusPlugin/src/Migrations';
    }

    /** @return list<string> */
    protected function getNamespacesOfMigrationsExecutedBefore(): array
    {
        return [
            'Sylius\Bundle\CoreBundle\Migrations',
        ];
    }
}
