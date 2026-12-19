<?php
/**
 * DuoLabs_LeggerioConnector
 */
declare(strict_types=1);

namespace DuoLabs\LeggerioConnector\Console\Command;

use DuoLabs\LeggerioConnector\Model\VarnishVcl;
use DuoLabs\LeggerioConnector\Model\VarnishWarmKey;
use Magento\Framework\Console\Cli;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\ConsoleOutputInterface;
use Symfony\Component\Console\Output\OutputInterface;

/**
 * bin/magento greenlight:varnish:vcl — prints the VCL snippet: mobile / desktop copies, split test, off cookies and,
 * since 0.8.2, feedback for the module's own requests (two parts; the first run creates the warm key).
 *
 * The output contains the per-install warm key: it goes into the VCL only, never into logs, tickets or git. Write it
 * with umask 077 and keep the VCL file readable by root and varnish only (mode 640 root:varnish). --new-key replaces
 * the key (rotation); a stored key that cannot be decrypted is never replaced silently.
 */
class VarnishVclCommand extends Command
{
    /**
     * @param VarnishVcl $varnishVcl
     * @param VarnishWarmKey $warmKey
     * @param string|null $name
     */
    public function __construct(
        private readonly VarnishVcl $varnishVcl,
        private readonly VarnishWarmKey $warmKey,
        ?string $name = null
    ) {
        parent::__construct($name);
    }

    public const OPTION_NEW_KEY = 'new-key';

    /**
     * @inheritDoc
     */
    protected function configure(): void
    {
        $this->setName('greenlight:varnish:vcl')
            ->setDescription(
                'Print the Varnish VCL snippet: mobile / desktop copies, split test, off cookies, warm-up feedback'
            )
            ->addOption(
                self::OPTION_NEW_KEY,
                null,
                InputOption::VALUE_NONE,
                'Replace the warm key (rotation); install the printed VCL and reload Varnish right after'
            );
    }

    /**
     * @inheritDoc
     */
    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $errors = $output instanceof ConsoleOutputInterface ? $output->getErrorOutput() : $output;
        $newKey = (bool)$input->getOption(self::OPTION_NEW_KEY);
        try {
            $warmKey = $this->warmKey->ensure($newKey);
        } catch (\RuntimeException $e) {
            $errors->writeln('<error>' . $e->getMessage() . '</error>');

            return Cli::RETURN_FAILURE;
        }
        if ($newKey) {
            $errors->writeln(
                '<comment>New warm key created. Install this VCL and reload Varnish (varnishreload) now: until then'
                . ' the warm-up gets no feedback behind Varnish.</comment>'
            );
        }
        $output->writeln('# Leggerio VCL snippet, two parts. Each part replaces an older Leggerio part in the same');
        $output->writeln('# subroutine of the VCL Magento generated for your shop; reload Varnish (varnishreload)');
        $output->writeln('# and Flush Magento Cache once. It contains a secret key: keep it out of logs, tickets and');
        $output->writeln('# git; write it with umask 077, VCL file mode 640 root:varnish.');
        $output->writeln('# vcl_hash needs no change: pages answer with "Vary: X-GL-Device, X-GL-Variant".');
        $output->writeln(
            '# Without X-GL-Device every device gets the mobile copy; without X-GL-Variant the split test'
        );
        $output->writeln('# does not run and off cookies are ignored. The off cookie names are part of the snippet:');
        $output->writeln('# install it again after changing them. Install both parts together: without them the');
        $output->writeln('# warm-up gets no feedback behind Varnish (back-off of 0.8.1).');
        $output->writeln('');
        $output->writeln('# --- Leggerio part 1: paste at the beginning of "sub vcl_recv {" ---');
        $output->writeln($this->varnishVcl->getSnippet());
        $output->writeln('# Warm-up feedback: only requests with the warm key are passed uncached and get X-GL-Ref.');
        $output->writeln($this->varnishVcl->getWarmRecvSnippet($warmKey));
        $output->writeln('# --- end of Leggerio part 1 ---');
        $output->writeln('');
        $output->writeln('# --- Leggerio part 2: paste at the beginning of "sub vcl_deliver {" ---');
        $output->writeln('# Only warm-up requests see the feedback headers X-GL-Ref / X-GL-Submit.');
        $output->writeln($this->varnishVcl->getDeliverSnippet());
        $output->writeln('# --- end of Leggerio part 2 ---');

        return Cli::RETURN_SUCCESS;
    }
}
