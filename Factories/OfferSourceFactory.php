<?php
namespace kabachello\Shopper\Factories;

use exface\Core\CommonLogic\UxonObject;
use exface\Core\DataTypes\PhpFilePathDataType;
use exface\Core\Exceptions\InvalidArgumentException;
use exface\Core\Factories\AbstractStaticFactory;
use exface\Core\Interfaces\WorkbenchInterface;
use kabachello\Shopper\Interfaces\OfferSources\OfferSourceInterface;

/**
 * Instantiates offer source prototypes from the `prototype_path` and `uxon_config` of offer sources
 * 
 * @author Andrej Kabachnik
 */
abstract class OfferSourceFactory extends AbstractStaticFactory
{
    /**
     * Creates an offer source from a PHP file path relative to the vendor folder
     * 
     * @param WorkbenchInterface $workbench
     * @param string $prototypePath e.g. `kabachello/shopper/OfferSources/KleinanzeigenDeScraper.php`
     * @param UxonObject|null $uxon
     * @throws InvalidArgumentException
     * @return OfferSourceInterface
     */
    public static function createFromPrototypePath(WorkbenchInterface $workbench, string $prototypePath, ?UxonObject $uxon = null) : OfferSourceInterface
    {
        $class = PhpFilePathDataType::findClassInVendorFile($workbench, $prototypePath);
        return static::createFromClass($workbench, $class, $uxon);
    }
    
    /**
     * Creates an offer source from a fully qualified PHP class name
     * 
     * @param WorkbenchInterface $workbench
     * @param string $class
     * @param UxonObject|null $uxon
     * @throws InvalidArgumentException
     * @return OfferSourceInterface
     */
    public static function createFromClass(WorkbenchInterface $workbench, string $class, ?UxonObject $uxon = null) : OfferSourceInterface
    {
        if (! class_exists($class) || ! is_a($class, OfferSourceInterface::class, true)) {
            throw new InvalidArgumentException('Invalid offer source prototype "' . $class . '": must be a class implementing ' . OfferSourceInterface::class);
        }
        return new $class($workbench, $uxon);
    }
}
