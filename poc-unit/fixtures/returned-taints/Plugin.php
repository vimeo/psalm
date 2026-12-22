<?php
use Psalm\Plugin\EventHandler\AddTaintsInterface;
use Psalm\Plugin\EventHandler\Event\AddRemoveTaintsEvent;
use Psalm\Plugin\PluginEntryPointInterface;
use Psalm\Plugin\RegistrationInterface;
use Psalm\Type\TaintKind;

final class Plugin implements PluginEntryPointInterface, AddTaintsInterface {
    public function __invoke(RegistrationInterface $registration, ?SimpleXMLElement $config = null): void {
        $registration->registerHooksFromClass(self::class);
    }
    public static function addTaints(AddRemoveTaintsEvent $event): int {
        $expr = $event->getExpr();
        return $expr instanceof PhpParser\Node\Expr\Variable && $expr->name === 'dirty' ? TaintKind::INPUT_HTML : 0;
    }
}
