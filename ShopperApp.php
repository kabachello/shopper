<?php
namespace kabachello\Shopper;

use exface\Core\CommonLogic\AppInstallers\MySqlDatabaseInstaller;
use exface\Core\CommonLogic\Model\App;
use exface\Core\Exceptions\Model\MetaObjectNotFoundError;
use exface\Core\Interfaces\InstallerInterface;

/**
 * App container for the AI buying assistant `kabachello.Shopper`.
 * 
 * Registers the installers for the app's own MySQL database (`shopper_db` data source), the ETL flows
 * and the AI agents shipped with the app.
 * 
 * @author Andrej Kabachnik
 */
class ShopperApp extends App
{
    const DATA_SOURCE_UID = '0x11f2b028522f2dfab028025041000001';

    /**
     * {@inheritDoc}
     * @see \exface\Core\CommonLogic\Model\App::getInstaller()
     */
    public function getInstaller(InstallerInterface $injected_installer = null)
    {
        $installer = parent::getInstaller($injected_installer);
        
        // SQL schema
        try {
            $schemaInstaller = new MySqlDatabaseInstaller($this->getSelector());
            $schemaInstaller
                ->setDataSourceSelector(self::DATA_SOURCE_UID)
                ->setFoldersWithMigrations(['InitDB', 'Migrations']);
            $installer->addInstaller($schemaInstaller);
        } catch (MetaObjectNotFoundError $e) {
            $this->getWorkbench()->getLogger()->warning('Cannot init SQL schema installer for app ' . $this->getAliasWithNamespace() . ': no model there yet!');
        }
        
        // ETL flows (Model/ETL)
        if (class_exists('\\axenox\\ETL\\Common\\DataFlowInstaller')) {
            $installer->addInstaller(new \axenox\ETL\Common\DataFlowInstaller($this->getSelector()));
        }
        
        // AI agents
        if (class_exists('\\axenox\\GenAI\\Common\\AiAgentInstaller')) {
            $installer->addInstaller(new \axenox\GenAI\Common\AiAgentInstaller($this->getSelector()));
        }
        
        return $installer;
    }
}
