<?php

declare(strict_types=1);

// A WHMCS-shaped Capsule the DB-backed EventStore branches on. Once this file
// is loaded the class exists for the whole run, so the store's Capsule path —
// including the A10-02 owner-token fencing — runs against the fake table state
// below instead of falling back to the in-memory store.
namespace WHMCS\Database {

    if (!class_exists('WHMCS\Database\Capsule', false)) {
        final class Capsule
        {
            public static function table($name)
            {
                return new \FakeWhmcsCapsuleQuery((string) $name);
            }

            public static function connection()
            {
                return new \FakeWhmcsCapsuleConnection();
            }
        }
    }
}

namespace {

    use PaymosWhmcs\InMemoryEventStore;

    /**
     * Rows per table, keyed by primary key (event_id for the events table).
     * Reset between tests by paymos_whmcs_reset_test_state().
     */
    final class FakeWhmcsCapsuleState
    {
        /** @var array<string, array<string, array<string, mixed>>> */
        public static $tables = array();
        public static $insertError = null;
        public static $useWritePdoCalls = 0;
        public static $databaseName = 'whmcs_unit_db';
        public static $locks = array();
        public static $lastLockName = null;
        public static $lockOwned = true;
        public static $releaseError = null;

        public static function reset()
        {
            self::$tables = array();
            self::$insertError = null;
            self::$useWritePdoCalls = 0;
            self::$databaseName = 'whmcs_unit_db';
            self::$locks = array();
            self::$lastLockName = null;
            self::$lockOwned = true;
            self::$releaseError = null;
        }
    }

    final class FakeWhmcsCapsuleConnection
    {
        public function getPdo()
        {
            return new FakeWhmcsCapsulePdo();
        }
    }

    final class FakeWhmcsCapsulePdo
    {
        public function query($sql)
        {
            $stmt = $this->prepare($sql);
            $stmt->execute(array());
            return $stmt;
        }

        public function prepare($sql)
        {
            return new FakeWhmcsCapsuleStatement(preg_replace('/\s+/', ' ', trim((string) $sql)));
        }
    }

    final class FakeWhmcsCapsuleStatement
    {
        /** @var string */
        private $sql;
        /** @var mixed */
        private $result = false;

        public function __construct($sql)
        {
            $this->sql = (string) $sql;
        }

        public function execute(array $values = array())
        {
            if (stripos($this->sql, 'SELECT DATABASE()') === 0) {
                $this->result = FakeWhmcsCapsuleState::$databaseName;
                return true;
            }
            if (stripos($this->sql, 'SELECT GET_LOCK') === 0) {
                $name = (string) ($values[0] ?? '');
                FakeWhmcsCapsuleState::$lastLockName = $name;
                if (!empty(FakeWhmcsCapsuleState::$locks[$name])) {
                    $this->result = 0;
                    return true;
                }
                FakeWhmcsCapsuleState::$locks[$name] = true;
                $this->result = 1;
                return true;
            }
            if (stripos($this->sql, 'SELECT IS_USED_LOCK') === 0) {
                $name = (string) ($values[0] ?? '');
                $this->result = (FakeWhmcsCapsuleState::$lockOwned && !empty(FakeWhmcsCapsuleState::$locks[$name])) ? 1 : 0;
                return true;
            }
            if (stripos($this->sql, 'SELECT RELEASE_LOCK') === 0) {
                if (FakeWhmcsCapsuleState::$releaseError !== null) {
                    throw FakeWhmcsCapsuleState::$releaseError;
                }
                $name = (string) ($values[0] ?? '');
                unset(FakeWhmcsCapsuleState::$locks[$name]);
                $this->result = 1;
                return true;
            }
            return true;
        }

        public function fetchColumn()
        {
            return $this->result;
        }
    }

    /**
     * The slice of the Capsule query builder EventStore/InvoiceStore use.
     */
    final class FakeWhmcsCapsuleQuery
    {
        /** @var string */
        private $table;

        /** @var array<int, array{0: string, 1: string, 2: mixed}> */
        private $wheres = array();

        /** @var int|null */
        private $limitCount = null;

        /** @var array{0: string, 1: string}|null */
        private $orderBySpec = null;

        public function __construct($table)
        {
            $this->table = (string) $table;
        }

        public function useWritePdo()
        {
            FakeWhmcsCapsuleState::$useWritePdoCalls++;
            return $this;
        }

        public function where($column, $operator, $value = null)
        {
            if (func_num_args() === 2) {
                $this->wheres[] = array((string) $column, '=', $operator);
            } else {
                $this->wheres[] = array((string) $column, (string) $operator, $value);
            }

            return $this;
        }

        public function whereNotIn($column, array $values)
        {
            $this->wheres[] = array((string) $column, 'NOT IN', $values);
            return $this;
        }

        public function whereNotNull($column)
        {
            $this->wheres[] = array((string) $column, 'NOT NULL', null);
            return $this;
        }

        public function orderBy($column, $direction = 'asc')
        {
            $this->orderBySpec = array((string) $column, strtolower((string) $direction));
            return $this;
        }

        public function limit($count)
        {
            $this->limitCount = (int) $count;
            return $this;
        }

        /**
         * @param array<string, mixed> $row
         */
        private function matches(array $row)
        {
            foreach ($this->wheres as $condition) {
                list($column, $operator, $value) = $condition;
                $actual = isset($row[$column]) ? $row[$column] : null;
                switch ($operator) {
                    case '=':
                        if ((string) $actual !== (string) $value) {
                            return false;
                        }
                        break;
                    case '<>':
                        if ((string) $actual === (string) $value) {
                            return false;
                        }
                        break;
                    case '<':
                        if (!(is_numeric($actual) && (int) $actual < (int) $value)) {
                            return false;
                        }
                        break;
                    case '>=':
                        if ((string) $actual < (string) $value) {
                            return false;
                        }
                        break;
                    case 'NOT IN':
                        if (in_array((string) $actual, $value, true)) {
                            return false;
                        }
                        break;
                    case 'NOT NULL':
                        if ($actual === null) {
                            return false;
                        }
                        break;
                    default:
                        return false;
                }
            }

            return true;
        }

        public function get()
        {
            $rows = array();
            foreach (FakeWhmcsCapsuleState::$tables[$this->table] ?? array() as $row) {
                if ($this->matches($row)) {
                    $rows[] = (object) $row;
                }
            }
            if ($this->orderBySpec !== null) {
                list($col, $dir) = $this->orderBySpec;
                usort($rows, static function ($a, $b) use ($col, $dir) {
                    $av = isset($a->{$col}) ? $a->{$col} : 0;
                    $bv = isset($b->{$col}) ? $b->{$col} : 0;
                    $cmp = is_numeric($av) && is_numeric($bv) ? ($av <=> $bv) : strcmp((string) $av, (string) $bv);
                    return $dir === 'desc' ? -$cmp : $cmp;
                });
            }
            if ($this->limitCount !== null) {
                $rows = array_slice($rows, 0, $this->limitCount);
            }

            return $rows;
        }

        public function first()
        {
            $rows = $this->get();
            return count($rows) > 0 ? $rows[0] : null;
        }

        public function value($column)
        {
            $row = $this->first();
            return ($row !== null && isset($row->{$column})) ? $row->{$column} : null;
        }

        public function updateOrInsert(array $where, array $values)
        {
            $q = new self($this->table);
            foreach ($where as $k => $v) {
                $q->where($k, $v);
            }
            if ($q->update($values) === 0) {
                $this->insert(array_merge($where, $values));
            }
            return true;
        }

        public function insert(array $data)
        {
            if (FakeWhmcsCapsuleState::$insertError !== null) {
                throw FakeWhmcsCapsuleState::$insertError;
            }
            if (isset($data['event_id'])
                && isset(FakeWhmcsCapsuleState::$tables[$this->table][$data['event_id']])) {
                // MySQL would reject the duplicate PRIMARY KEY; the store
                // catches it and answers "already seen".
                $error = new PDOException('Duplicate entry for key PRIMARY: ' . $data['event_id']);
                $error->errorInfo = array('23000', 1062, $error->getMessage());
                throw $error;
            }

            if (isset($data['event_id'])) {
                FakeWhmcsCapsuleState::$tables[$this->table][$data['event_id']] = $data;

                return true;
            }

            FakeWhmcsCapsuleState::$tables[$this->table][] = $data;

            return true;
        }

        public function update(array $data)
        {
            $affected = 0;
            foreach (FakeWhmcsCapsuleState::$tables[$this->table] ?? array() as $key => $row) {
                if ($this->matches($row)) {
                    FakeWhmcsCapsuleState::$tables[$this->table][$key] = array_merge($row, $data);
                    $affected++;
                }
            }

            return $affected;
        }

        public function delete()
        {
            $affected = 0;
            foreach (FakeWhmcsCapsuleState::$tables[$this->table] ?? array() as $key => $row) {
                if ($this->matches($row)) {
                    unset(FakeWhmcsCapsuleState::$tables[$this->table][$key]);
                    $affected++;
                }
            }

            return $affected;
        }
    }

    function test_whmcs_event_store_commits_only_after_success()
    {
        $store = new InMemoryEventStore();

        assertTrueValue($store->remember('evt_1', 604800), 'first event remember must acquire a pending lock.');
        $store->release();
        assertTrueValue($store->remember('evt_1', 604800), 'released event must be retryable.');
        assertTrueValue($store->commit(), 'an in-memory commit of a pending reservation succeeds.');
        assertFalseValue($store->remember('evt_1', 604800), 'committed event must be treated as duplicate.');
    }

    function test_whmcs_event_storage_failure_is_not_reported_as_busy()
    {
        $adapter = new FakeWhmcsAdapter();
        FakeWhmcsCapsuleState::$insertError = new PDOException('Database unavailable');
        $body = json_encode(whmcs_invoice_event('evt_db_failure', 'invoice.paid', 'paid'));
        $result = (new PaymosWhmcs\CallbackProcessor($adapter, whmcs_store_with_invoice(), new PaymosWhmcs\EventStore()))->handle(
            $body, whmcs_signed_header('whsec_sandbox', $body, time()), whmcs_gateway_params());
        assertSameValue(500, $result->statusCode(), 'INSERT storage failure must return 500, never busy/409.');
        assertSameValue(0, count($adapter->payments), 'Storage failure must not credit payment.');
        FakeWhmcsCapsuleState::$insertError = new PDOException('Duplicate');
        FakeWhmcsCapsuleState::$insertError->errorInfo = array('23000', 1062, 'Duplicate');
        assertFalseValue((new PaymosWhmcs\EventStore())->remember('evt_insert_race', 604800), 'A duplicate INSERT race must remain a reservation conflict.');
    }

    function test_whmcs_db_event_store_tells_a_locked_event_from_a_committed_one()
    {
        // BUG-103: remember() says "seen" for both; isCommitted() must not.
        FakeWhmcsCapsuleState::reset();
        $first = new PaymosWhmcs\EventStore();
        assertTrueValue($first->remember('evt_db', 604800), 'first delivery takes the lock.');

        $retry = new PaymosWhmcs\EventStore();
        assertFalseValue($retry->remember('evt_db', 604800), 'a retry while the lock is held is not new.');
        assertFalseValue($retry->isCommitted('evt_db'), 'a locked, uncommitted event is not committed.');

        assertTrueValue($first->commit(), 'the owner commits its own reservation.');
        assertTrueValue($retry->isCommitted('evt_db'), 'after commit the event is committed.');
    }

    /**
     * A10-02: a delivery whose reservation expired must not delete the
     * successor's row, and while the successor is still busy a third delivery
     * must be rejected as in-flight until the successor commits.
     */
    function test_whmcs_stale_owner_release_does_not_touch_the_successor()
    {
        FakeWhmcsCapsuleState::reset();
        $events = 'mod_paymos_events';
        $ownerA = new PaymosWhmcs\EventStore();
        assertTrueValue($ownerA->remember('evt_stale_release', 604800), 'delivery A reserves the event.');

        // Delivery A is stalled past its 300s reservation: rewind the row's
        // expiry so the next remember() prunes it and takes the id over.
        FakeWhmcsCapsuleState::$tables[$events]['evt_stale_release']['expires_at'] = time() - 1;

        $ownerB = new PaymosWhmcs\EventStore();
        assertTrueValue($ownerB->remember('evt_stale_release', 604800), 'delivery B takes over the expired reservation.');
        $tokenB = (string) FakeWhmcsCapsuleState::$tables[$events]['evt_stale_release']['owner_token'];
        assertTrueValue($tokenB !== '', 'the successor row must carry its own owner token.');

        // A wakes up and fails: its release() must complete silently and leave B's row.
        $ownerA->release();
        assertTrueValue(isset(FakeWhmcsCapsuleState::$tables[$events]['evt_stale_release']), 'a stale release must not delete the successor reservation.');
        assertSameValue($tokenB, (string) FakeWhmcsCapsuleState::$tables[$events]['evt_stale_release']['owner_token'], 'the successor row must keep its own token.');

        // While B is busy, a third delivery is rejected as in-flight, not duplicate.
        $ownerC = new PaymosWhmcs\EventStore();
        assertFalseValue($ownerC->remember('evt_stale_release', 604800), 'a third delivery while B is busy must lose the race.');
        assertFalseValue($ownerC->isCommitted('evt_stale_release'), 'the event is not committed while B is still processing.');

        assertTrueValue($ownerB->commit(), 'the successor commits its own reservation.');
        assertTrueValue($ownerC->isCommitted('evt_stale_release'), 'after B commits the event is a duplicate.');
    }

    /**
     * A10-02: a stale delivery's commit() must report lost ownership (false)
     * and must not extend the successor's short reservation into a committed
     * one.
     */
    function test_whmcs_stale_owner_commit_does_not_confirm_the_successor()
    {
        FakeWhmcsCapsuleState::reset();
        $events = 'mod_paymos_events';
        $ownerA = new PaymosWhmcs\EventStore();
        assertTrueValue($ownerA->remember('evt_stale_commit', 604800), 'delivery A reserves the event.');

        FakeWhmcsCapsuleState::$tables[$events]['evt_stale_commit']['expires_at'] = time() - 1;

        $ownerB = new PaymosWhmcs\EventStore();
        assertTrueValue($ownerB->remember('evt_stale_commit', 604800), 'delivery B takes over the expired reservation.');
        $reservedByB = (int) FakeWhmcsCapsuleState::$tables[$events]['evt_stale_commit']['expires_at'];

        assertFalseValue($ownerA->commit(), 'a stale commit must report lost ownership, not success.');
        assertSameValue($reservedByB, (int) FakeWhmcsCapsuleState::$tables[$events]['evt_stale_commit']['expires_at'], "a stale commit must not extend the successor's reservation.");
        assertFalseValue($ownerB->isCommitted('evt_stale_commit'), "B's row must still look busy, not committed.");

        $ownerC = new PaymosWhmcs\EventStore();
        assertFalseValue($ownerC->remember('evt_stale_commit', 604800), 'C is still rejected while B is busy.');

        assertTrueValue($ownerB->commit(), 'the successor commits its own reservation.');
        assertTrueValue($ownerC->isCommitted('evt_stale_commit'), 'after B commits the event is a duplicate.');
    }

    /**
     * A10-02: owner tokens come from random_bytes, not the clock — two
     * reservations taken within the same second can never share a token.
     */
    function test_whmcs_owner_tokens_do_not_collide_within_the_same_second()
    {
        FakeWhmcsCapsuleState::reset();
        $events = 'mod_paymos_events';
        $first = new PaymosWhmcs\EventStore();
        $second = new PaymosWhmcs\EventStore();

        assertTrueValue($first->remember('evt_token_a', 604800), 'first reservation.');
        assertTrueValue($second->remember('evt_token_b', 604800), 'second reservation in the same second.');

        $tokenA = (string) FakeWhmcsCapsuleState::$tables[$events]['evt_token_a']['owner_token'];
        $tokenB = (string) FakeWhmcsCapsuleState::$tables[$events]['evt_token_b']['owner_token'];

        assertTrueValue((bool) preg_match('/^[0-9a-f]{32}$/', $tokenA), 'owner token must be 16 random bytes as hex.');
        assertTrueValue((bool) preg_match('/^[0-9a-f]{32}$/', $tokenB), 'owner token must be 16 random bytes as hex.');
        assertTrueValue($tokenA !== $tokenB, 'two reservations in the same second must not share an owner token.');
        assertSameValue(
            (int) FakeWhmcsCapsuleState::$tables[$events]['evt_token_a']['created_at'],
            (int) FakeWhmcsCapsuleState::$tables[$events]['evt_token_b']['created_at'],
            'precondition: both rows were written in the same second.'
        );
    }

    /**
     * A10-02: commit() with nothing pending, or against a row taken over by a
     * successor, is a quiet non-success (zero affected rows), never an error.
     */
    function test_whmcs_zero_row_commit_is_reported_as_not_owned()
    {
        FakeWhmcsCapsuleState::reset();
        $events = 'mod_paymos_events';
        $store = new PaymosWhmcs\EventStore();

        assertFalseValue($store->commit(), 'commit without a pending reservation must report non-success.');

        assertTrueValue($store->remember('evt_zero_rows', 604800), 'reserve before losing the row.');
        FakeWhmcsCapsuleState::$tables[$events]['evt_zero_rows']['expires_at'] = time() - 1;
        $successor = new PaymosWhmcs\EventStore();
        assertTrueValue($successor->remember('evt_zero_rows', 604800), 'the successor takes the expired id over.');
        assertFalseValue($store->commit(), 'a commit that matched zero rows must report lost ownership.');
        assertTrueValue(isset(FakeWhmcsCapsuleState::$tables[$events]['evt_zero_rows']), 'the failed commit must leave the successor row in place.');
    }

    function test_whmcs_event_store_uses_write_pdo_and_handles_string_1062_duplicate()
    {
        FakeWhmcsCapsuleState::reset();
        $store = new PaymosWhmcs\EventStore();

        assertTrueValue($store->remember('evt_write_pdo', 604800), 'first remember succeeds.');
        assertTrueValue(FakeWhmcsCapsuleState::$useWritePdoCalls >= 1, 'remember() read must force useWritePdo().');
        $callsAfterRemember = FakeWhmcsCapsuleState::$useWritePdoCalls;

        assertFalseValue($store->isCommitted('evt_write_pdo'), 'uncommitted event is not committed.');
        assertTrueValue(FakeWhmcsCapsuleState::$useWritePdoCalls > $callsAfterRemember, 'isCommitted() read must force useWritePdo().');

        // String errorInfo[1] === '1062' must also be recognized as a duplicate race (not 500).
        $dup = new PDOException('Duplicate entry');
        $dup->errorInfo = array('23000', '1062', 'Duplicate entry');
        FakeWhmcsCapsuleState::$insertError = $dup;
        assertFalseValue((new PaymosWhmcs\EventStore())->remember('evt_str_1062', 604800), 'String 1062 error code must be treated as duplicate reservation.');
    }

    function test_whmcs_adapter_lock_key_is_db_namespaced_bounded_and_release_safe()
    {
        FakeWhmcsCapsuleState::reset();
        $adapter = new PaymosWhmcs\WhmcsAdapter();

        FakeWhmcsCapsuleState::$databaseName = 'whmcs_tenant_alpha';
        $result = $adapter->withInvoiceLock(42, static function () use ($adapter) {
            $adapter->assertInvoiceLockOwned(42);
            return 'ok';
        });
        $lockAlpha = FakeWhmcsCapsuleState::$lastLockName;
        assertSameValue('ok', $result, 'lock callback result must be returned.');
        assertTrueValue(is_string($lockAlpha) && strlen($lockAlpha) <= 64, 'lock key must stay within MySQL 64-char limit.');

        FakeWhmcsCapsuleState::$databaseName = 'whmcs_tenant_beta';
        $adapter->withInvoiceLock(42, static function () {});
        $lockBeta = FakeWhmcsCapsuleState::$lastLockName;
        assertTrueValue($lockAlpha !== $lockBeta, 'different database names must produce distinct lock keys.');

        // Failing RELEASE_LOCK in finally must not mask the original return value or exception.
        FakeWhmcsCapsuleState::$releaseError = new RuntimeException('Connection gone away during RELEASE_LOCK');
        $preserved = $adapter->withInvoiceLock(42, static function () { return 'preserved'; });
        assertSameValue('preserved', $preserved, 'RELEASE_LOCK failure in finally must not mask action return value.');

        FakeWhmcsCapsuleState::$locks = array();
        $caughtOriginal = '';
        try {
            $adapter->withInvoiceLock(42, static function () {
                throw new RuntimeException('original_action_error');
            });
        } catch (RuntimeException $e) {
            $caughtOriginal = $e->getMessage();
        }
        assertSameValue('original_action_error', $caughtOriginal, 'RELEASE_LOCK failure in finally must not mask original exception.');

        // Lost lock ownership fails assertInvoiceLockOwned with InfrastructureException.
        FakeWhmcsCapsuleState::$releaseError = null;
        FakeWhmcsCapsuleState::$locks = array();
        $lostCaught = false;
        try {
            $adapter->withInvoiceLock(42, static function () use ($adapter) {
                FakeWhmcsCapsuleState::$lockOwned = false;
                $adapter->assertInvoiceLockOwned(42);
            });
        } catch (PaymosWhmcs\InfrastructureException $e) {
            $lostCaught = true;
        }
        assertTrueValue($lostCaught, 'lost lock ownership must throw InfrastructureException.');
    }
}
