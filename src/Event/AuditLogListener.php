<?php
declare(strict_types=1);

namespace App\Event;

use App\Service\AuditLogService;
use Cake\Datasource\EntityInterface;
use Cake\Event\EventInterface;
use Cake\Event\EventListenerInterface;
use Cake\Event\EventManager;
use Cake\ORM\Table;
use Closure;
use ReflectionFunction;

/**
 * Hears every record the ORM saves or deletes, on every table, and hands it to
 * the audit log.
 *
 * Registered on the global event manager (Application::bootstrap()), so a table
 * added later is logged without anything to do. It only writes while a signed-in
 * user is making a request: see AuditLogService::active().
 *
 * afterSave runs inside the save's transaction: if the save is rolled back, so
 * is its log line.
 */
class AuditLogListener implements EventListenerInterface
{
    /**
     * Attach the listener to an event manager, once.
     *
     * The application boots again for every request of the integration tests,
     * on the same global manager: a second listener would write every line twice.
     *
     * @param \Cake\Event\EventManager $manager The global event manager.
     * @return void
     */
    public static function register(EventManager $manager): void
    {
        foreach ($manager->listeners('Model.afterSave') as $listener) {
            // The manager keeps each handler as a closure bound to its listener.
            $callable = $listener['callable'] ?? null;
            if ($callable instanceof Closure && (new ReflectionFunction($callable))->getClosureThis() instanceof self) {
                return;
            }
        }

        $manager->on(new self());
    }

    /**
     * @return array<string, mixed>
     */
    public function implementedEvents(): array
    {
        return [
            // Last, after the table's own callbacks have set their fields.
            'Model.afterSave' => ['callable' => 'afterSave', 'priority' => 1000],
            'Model.afterDelete' => ['callable' => 'afterDelete', 'priority' => 1000],
        ];
    }

    /**
     * @param \Cake\Event\EventInterface<\Cake\ORM\Table> $event The event.
     * @param \Cake\Datasource\EntityInterface $entity The record saved.
     * @return void
     */
    public function afterSave(EventInterface $event, EntityInterface $entity): void
    {
        $table = $event->getSubject();
        if ($table instanceof Table) {
            AuditLogService::entitySaved($table, $entity);
        }
    }

    /**
     * @param \Cake\Event\EventInterface<\Cake\ORM\Table> $event The event.
     * @param \Cake\Datasource\EntityInterface $entity The record deleted.
     * @return void
     */
    public function afterDelete(EventInterface $event, EntityInterface $entity): void
    {
        $table = $event->getSubject();
        if ($table instanceof Table) {
            AuditLogService::entityDeleted($table, $entity);
        }
    }
}
