<?php

namespace Kanboard\Plugin\AdvancedModelContextProtocol;

use Kanboard\Core\Plugin\Base;
use Kanboard\Core\Translator;
use Kanboard\Core\Security\Role;

/**
 * Model Context Protocol Plugin
 *
 * @package  Kanboard\Plugin\AdvancedModelContextProtocol
 */
class Plugin extends Base
{
    public function initialize()
    {
        // Attach the MCP panel to Settings → Integrations (admin view)
        $this->template->hook->attach(
            'template:config:integrations',
            'AdvancedModelContextProtocol:config/integration'
        );

        // Attach the same panel to the per-user integrations page so that
        // regular (non-admin) users can reach and rotate their own token
        $this->template->hook->attach(
            'template:user:integrations',
            'AdvancedModelContextProtocol:config/integration'
        );

        // Outside the settings/profile <form>. The partial sets a request
        // flag; this template no-ops on every other page.
        $this->template->hook->attach(
            'template:layout:bottom',
            'AdvancedModelContextProtocol:config/forms'
        );

        $this->template->setTemplateOverride(
            'web_notification/show',
            'AdvancedModelContextProtocol:web_notification/show'
        );
        $this->template->hook->attach(
            'template:layout:top',
            'AdvancedModelContextProtocol:config/rotation_notice'
        );

        // handle: public endpoint – no session required, token-authenticated
        $this->applicationAccessMap->add(
            'AdvancedModelContextProtocolController',
            'handle',
            Role::APP_PUBLIC
        );

        // generateToken: any authenticated user may rotate their own token
        $this->applicationAccessMap->add(
            'AdvancedModelContextProtocolController',
            'generateToken',
            Role::APP_USER
        );

        // saveUrlTokenSetting: instance-wide query-string policy, admins only
        $this->applicationAccessMap->add(
            'AdvancedModelContextProtocolController',
            'saveUrlTokenSetting',
            Role::APP_ADMIN
        );
        $this->applicationAccessMap->add(
            'AdvancedModelContextProtocolController',
            'saveTokenRotation',
            Role::APP_ADMIN
        );
        $this->applicationAccessMap->add(
            'AdvancedModelContextProtocolController',
            'saveInstanceSettings',
            Role::APP_ADMIN
        );

        // saveGateway: the session user may toggle only their own endpoints
        $this->applicationAccessMap->add(
            'AdvancedModelContextProtocolController',
            'saveGateway',
            Role::APP_USER
        );
    }

    public function onStartup()
    {
        Translator::load($this->languageModel->getCurrentLanguage(), __DIR__ . '/Locale');
    }

    public function getClasses()
    {
        return [
            'Plugin\AdvancedModelContextProtocol\Controller' => [
                'AdvancedModelContextProtocolController',
            ],
            'Plugin\AdvancedModelContextProtocol\Model' => [
                'McpTokenModel',
                'McpEndpointGatewayModel',
            ],
        ];
    }

    public function getPluginName()
    {
        return 'AdvancedModelContextProtocol';
    }

    public function getPluginDescription()
    {
        return t('Provides MCP server functionality for full Kanboard control via Model Context Protocol');
    }

    public function getPluginAuthor()
    {
        return 'Christian Starr';
    }

    public function getPluginVersion()
    {
        return '1.2.4';
    }

    public function getPluginHomepage()
    {
        return 'https://github.com/alejivo/advanced-kanboard-mcp';
    }

    public function getCompatibleVersion()
    {
        return '>=1.2.0';
    }
}
