<?php
declare(strict_types=1);

namespace DuoLabs\LeggerioConnector\Model;

use Magento\Framework\ObjectManagerInterface;

/**
 * Page cache identifier of the current request, on every supported Magento version.
 *
 * Magento 2.4.7 introduced Magento\Framework\App\PageCache\IdentifierInterface; before that only the class
 * Identifier exists. A constructor argument typed with the interface stops setup:di:compile on 2.4.6 and older
 * (seen on a 2.4.6 shop), so the object is resolved by name at run time: the interface where it exists (its
 * preference is what the page cache itself uses), the class otherwise.
 */
class PageRef
{
    // phpcs:ignore Magento2.PHP.LiteralNamespaces -- resolved by name at run time (2.4.6 has no interface)
    private const INTERFACE_NAME = 'Magento\Framework\App\PageCache\IdentifierInterface';
    // phpcs:ignore Magento2.PHP.LiteralNamespaces -- resolved by name at run time (2.4.6 has no interface)
    private const CLASS_NAME = 'Magento\Framework\App\PageCache\Identifier';

    /**
     * @var object|null
     */
    private ?object $identifier = null;

    /**
     * @param ObjectManagerInterface $objectManager
     */
    public function __construct(private readonly ObjectManagerInterface $objectManager)
    {
    }

    /**
     * Page cache identifier of the current request.
     *
     * @return string
     */
    public function getValue(): string
    {
        if ($this->identifier === null) {
            $this->identifier = $this->objectManager->get(
                interface_exists(self::INTERFACE_NAME) ? self::INTERFACE_NAME : self::CLASS_NAME
            );
        }

        return (string)$this->identifier->getValue();
    }
}
