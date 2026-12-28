<?php
namespace kabachello\Shopper\Exceptions;

use exface\Core\CommonLogic\UxonObject;
use exface\Core\Exceptions\RuntimeException;
use exface\Core\Factories\WidgetFactory;
use exface\Core\Widgets\DebugMessage;
use kabachello\Shopper\Interfaces\OfferSources\OfferSourceInterface;

/**
 * Exception thrown if an offer source cannot read its shop: unexpected responses, changed HTML, etc.
 * 
 * @author Andrej Kabachnik
 */
class OfferSourceError extends RuntimeException
{
    private OfferSourceInterface $offerSource;
    private ?string $url = null;
    
    /**
     * @param OfferSourceInterface $offerSource
     * @param string $message
     * @param string|null $url
     * @param string|null $alias
     * @param \Throwable|null $previous
     */
    public function __construct(OfferSourceInterface $offerSource, string $message, ?string $url = null, ?string $alias = null, ?\Throwable $previous = null)
    {
        parent::__construct($message, $alias, $previous);
        $this->offerSource = $offerSource;
        $this->url = $url;
    }
    
    /**
     * @return OfferSourceInterface
     */
    public function getOfferSource() : OfferSourceInterface
    {
        return $this->offerSource;
    }
    
    /**
     * URL of the shop page, that caused the error (if known)
     * 
     * @return string|null
     */
    public function getUrl() : ?string
    {
        return $this->url;
    }
    
    /**
     * {@inheritDoc}
     * @see \exface\Core\Exceptions\ExceptionTrait::createDebugWidget()
     */
    public function createDebugWidget(DebugMessage $debug_widget)
    {
        $debug_widget = parent::createDebugWidget($debug_widget);
        $config = $this->offerSource->exportUxonObject();
        $md = '## Offer source `' . get_class($this->offerSource) . '`'
            . ($this->url !== null ? "\n\nURL: <{$this->url}>" : '')
            . "\n\n### Configuration\n\n```json\n" . ($config !== null ? $config->toJson(true) : '{}') . "\n```";
        $tab = $debug_widget->createTab();
        $tab->setCaption('Offer source');
        $tab->addWidget(WidgetFactory::createFromUxonInParent($tab, new UxonObject([
            'widget_type' => 'Markdown',
            'width' => '100%',
            'height' => '100%',
            'value' => $md
        ])));
        $debug_widget->addTab($tab);
        return $debug_widget;
    }
}
