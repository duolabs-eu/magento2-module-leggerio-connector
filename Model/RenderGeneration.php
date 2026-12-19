<?php
/**
 * DuoLabs_LeggerioConnector
 */
declare(strict_types=1);

namespace DuoLabs\LeggerioConnector\Model;

/**
 * Generation of the page row as read at the start of the request, before Magento renders the page.
 *
 * Built-in page cache: on a miss of Kernel::load() (KernelPlugin → OriginDelivery::beforeRender()) the generation of
 * the page about to be rendered is read once and kept here. PageSubmitter::handle() guards the shutdown write with it
 * (PageRepository::saveSubmitted()), so an invalidation that commits WHILE the page renders makes that render an
 * outdated one; the row read after the render would already carry the raised generation and let it through.
 *
 * One instance per request (shared in the object manager, never static): Magento builds the object graph anew for
 * every HTTP request. Bound to the ref, so a page cache identifier that changes during the render (vary string) simply
 * finds no value. The class does not implement ResetAfterRequestInterface, which exists only from Magento 2.4.7 (on
 * 2.4.6 setup:di:compile fails with "Interface not found"), and needs no reset: it is filled only by the frontend
 * KernelPlugin (etc/frontend/di.xml), which the 2.4.7+ application server (GraphQL only) never runs.
 */
class RenderGeneration
{
    /**
     * @var array<string, int|null> ref => generation (null: the page had no row)
     */
    private array $generations = [];

    /**
     * Remember the generation of a page row read before its render.
     *
     * @param string $ref
     * @param int|null $generation Null: no row
     * @return void
     */
    public function remember(string $ref, ?int $generation): void
    {
        $this->generations[$ref] = $generation;
    }

    /**
     * Generation remembered for the page; false when none was read before the render.
     *
     * @param string $ref
     * @return int|false|null The generation read before the render, null: there was no row, false: nothing was
     *                        read before the render of this page (page cache hit, Varnish, CLI)
     */
    public function get(string $ref): int|false|null
    {
        return array_key_exists($ref, $this->generations) ? $this->generations[$ref] : false;
    }
}
