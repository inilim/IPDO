<?php

declare(strict_types=1);

namespace Inilim\IPDO;

use PDO;
use PDOStatement;
use Inilim\IPDO\Util;
use Inilim\IPDO\IPDOResult;
use Inilim\IPDO\DTO\ByteParamDTO;
use Inilim\IPDO\DTO\QueryParamDTO;
use Inilim\IPDO\Exception\IPDOException;

/**
 * @psalm-import-type TYPE_PARAM from QueryParamDTO
 * @psalm-import-type TYPE_PARAM_IN from QueryParamDTO
 * 
 * @psalm-type TYPE_FETCH_VOID     = void
 * @psalm-type TYPE_FETCH_ONCE     = array<string,string|null|float|int>
 * @psalm-type TYPE_FETCH_ALL      = (array<string,string|null|float|int>)[]
 * @psalm-type TYPE_FETCH_ONCE_NUM = (string|null|float|int)[]
 * @psalm-type TYPE_FETCH_ALL_NUM  = ((string|null|float|int)[])[]
 * @psalm-type TYPE_FETCH_GENERATOR_ASSOC = \Generator<int,array<string,string|null|float|int>>
 * @psalm-type TYPE_FETCH_GENERATOR_NUM = \Generator<int,array<int,string|null|float|int>>
 * 
 * @psalm-type TYPE_FN_EXEC = ($fetch is 1 ? TYPE_FETCH_ONCE : ($fetch is 2 ? TYPE_FETCH_ALL : ($fetch is 4 ? TYPE_FETCH_ONCE_NUM : ($fetch is 3 ? TYPE_FETCH_ALL_NUM : ($fetch is 5 ? TYPE_FETCH_GENERATOR_ASSOC : ($fetch is 6 ? TYPE_FETCH_GENERATOR_NUM : ($fetch is 7 ? TYPE_FETCH_VOID : IPDOResult)))))))
 */
abstract class IPDO
{
    const FETCH_ALL       = 2,
        FETCH_ONCE        = 1,
        FETCH_IPDO_RESULT = 0,
        FETCH_ALL_NUM     = 3,
        FETCH_ONCE_NUM    = 4,
        FETCH_GENERATOR_ASSOC = 5,
        FETCH_GENERATOR_NUM = 6,
        FETCH_VOID = 7
        // 
    ;

    protected string $nameDB;

    /**
     * @var array<int|string,mixed>
     */
    protected array $options;
    /**
     * Соединение с БД PDO
     */
    protected ?PDO $connect = null;
    /**
     * статус последнего запроса
     */
    protected bool $lastStatus = false;
    /**
     * количество соединений
     */
    protected int $countConnect = 0;
    /**
     * количество задейственных строк поледнего запроса.
     */
    protected int $countTouch   = 0;
    protected int $lastInsertID = -1;
    protected ?string $rawLastInsertID = null;

    /**
     * @param self::FETCH_*|array<string,TYPE_PARAM|TYPE_PARAM_IN[]> $values
     * @param self::FETCH_* $fetch default self::FETCH_VOID
     * 
     * @return TYPE_FN_EXEC
     * 
     * @throws \InvalidArgumentException
     * @throws IPDOException
     */
    function exec(
        string $query,
        $values    = [],
        int $fetch = self::FETCH_VOID
    ) {
        if (\is_int($values)) {
            $fetch  = $values;
            $values = [];
        }

        $this->lastStatus      = true;
        $this->countTouch      = 0;
        $this->lastInsertID    = -1;
        $this->rawLastInsertID = null;
        return $this->fetchResult(
            $this->tryProcess(new QueryParamDTO($query, $values)),
            $fetch
        );
    }

    /**
     * @param array<string,TYPE_PARAM|TYPE_PARAM_IN[]> $values
     */
    function exists(string $query, array $values = []): bool
    {
        $sql = \sprintf('SELECT EXISTS (%s) AS `0`', $query);
        $result = $this->exec($sql, $values, self::FETCH_ONCE_NUM);
        return (bool) $result[0];
    }

    /**
     * получить статус последнего запроса. В случаи отсутствия запроса выдаст false
     */
    function status(): bool
    {
        if (null === $this->connect) {
            return false;
        }
        return $this->lastStatus;
    }

    /**
     * @return array<int|string,mixed>
     */
    function getOptions(): array
    {
        return $this->options;
    }

    function getNameDb(): string
    {
        return $this->nameDB;
    }

    function getPDO(): ?PDO
    {
        return $this->connect;
    }

    /**
     * @return static
     */
    function setPDO(PDO $pdo)
    {
        $this->connect = $pdo;
        return $this;
    }

    /**
     * закрыть соединение с базой
     */
    function close(): void
    {
        $this->connect = null;
    }

    /**
     * возвращает количество задейственных строк последнего запроса. Запросы типа SELECT тоже считаются!
     */
    function involved(): int
    {
        if (null === $this->connect) {
            return -1;
        }
        return $this->countTouch;
    }

    /**
     * получить автоинкремент. в противном случаи вернет -1
     * @deprecated use getLastInsertID()
     */
    function getLastInsert(): int
    {
        return $this->getLastInsertID();
    }

    /**
     * получить автоинкремент. в противном случаи вернет -1
     */
    function getLastInsertID(): int
    {
        if (null === $this->connect) {
            return -1;
        }
        return $this->lastInsertID;
    }

    function getRawLastInsertID(): ?string
    {
        return $this->rawLastInsertID;
    }

    /**
     * init connection
     * @throws \PDOException
     * @return static
     */
    function connect()
    {
        if (null === $this->connect) {
            $this->connectDB();
        }

        return $this;
    }

    /**
     * Whether an actual connection to the database is established.
     *
     * @phpstan-assert-if-true !null $this->connect
     */
    function isConnected(): bool
    {
        return null !== $this->connect;
    }

    /**
     * @deprecated use isConnected
     * @phpstan-assert-if-true !null $this->connect
     */
    function hasConnect(): bool
    {
        return null !== $this->connect;
    }

    /**
     * активируем транзакцию, если мы повторно активируем транзакцию выдаст false
     */
    function begin(): bool
    {
        if (null === $this->connect) {
            return false;
        }
        if ($this->connect->inTransaction()) {
            return false;
        }
        $this->connect->beginTransaction();
        return true;
    }

    function rollBack(): void
    {
        if (null === $this->connect) {
            return;
        }
        if ($this->inTransaction()) {
            $this->connect->rollBack();
        }
    }

    function commit(): bool
    {
        if (null === $this->connect) {
            return false;
        }
        if ($this->inTransaction()) {
            return $this->connect->commit();
        }
        return false;
    }

    /**
     * @deprecated use transaction_v2()
     * 
     * @template V
     * @param \Closure(static $self, V ...$args): void $callable
     * @param V ...$args
     * @return static
     * @throws IPDOException|\Throwable
     */
    function transaction(\Closure $callable, ...$args)
    {
        $this->transaction_v2($callable, ...$args);
        return $this;
    }

    /**
     * @template V
     * @template T
     * 
     * @param \Closure(static $self, V ...$args): T $callback
     * @param V ...$args
     * @return T
     * @throws IPDOException|\Throwable
     */
    function transaction_v2(\Closure $callback, ...$args)
    {
        $this->connectDB();
        if (!$this->begin()) {
            throw new IPDOException([
                'message' => 'Begin failed',
            ]);
        }

        try {
            $result = $callback($this, ...$args);
        } catch (\Throwable $e) {
            $this->rollBack();
            throw $e;
        }

        if (!$this->commit()) {
            $this->rollBack();
            throw new IPDOException([
                'message' => 'Commit failed',
            ]);
        }

        return $result;
    }

    function inTransaction(): bool
    {
        if (null === $this->connect) {
            return false;
        }
        return $this->connect->inTransaction();
    }

    // ---------------------------------------------
    // 
    // ---------------------------------------------

    /**
     * @param self::FETCH_* $fetch
     * @return IPDOResult|TYPE_FETCH_ALL|TYPE_FETCH_ALL_NUM|TYPE_FETCH_ONCE|TYPE_FETCH_ONCE_NUM|TYPE_FETCH_GENERATOR_ASSOC|TYPE_FETCH_GENERATOR_NUM|TYPE_FETCH_VOID
     */
    protected function fetchResult(IPDOResult $result, int $fetch)
    {
        if (self::FETCH_VOID === $fetch) {
            return;
        }
        if (self::FETCH_IPDO_RESULT === $fetch) {
            return $result;
        }

        $stm = $result->getStatement();
        try {
            if (self::FETCH_ONCE_NUM === $fetch) {
                /** @var TYPE_FETCH_ONCE_NUM|false $list */
                $list = $stm->fetch(PDO::FETCH_NUM);
            } elseif (self::FETCH_ONCE === $fetch) {
                /** @var TYPE_FETCH_ONCE|false $list */
                $list = $stm->fetch(PDO::FETCH_ASSOC);
            } elseif (self::FETCH_ALL === $fetch) {
                /** @var TYPE_FETCH_ALL $list */
                $list = $stm->fetchAll(PDO::FETCH_ASSOC);
            } elseif (self::FETCH_ALL_NUM === $fetch) {
                /** @var TYPE_FETCH_ALL_NUM $list */
                $list = $stm->fetchAll(PDO::FETCH_NUM);
            } else {
                return $this->createGenerator($stm, $fetch);
            }
        } catch (\PDOException $e) {
            throw new IPDOException([
                'message'          => $e->getMessage(),
                'code'             => $e->getCode(),
                'exception_object' => $e,
            ]);
        }

        return \is_array($list) ? $list : [];
    }

    /**
     * @param self::FETCH_* $fetch
     * @return TYPE_FETCH_GENERATOR_ASSOC|TYPE_FETCH_GENERATOR_NUM
     */
    protected function createGenerator(PDOStatement $stm, int $fetch): \Generator
    {
        if ($fetch === self::FETCH_GENERATOR_ASSOC) {
            $stm->setFetchMode(PDO::FETCH_ASSOC);

            while ($row = $stm->fetch()) {
                /** @var array<string, float|int|string|null> $row */
                yield $row;
            }
        } else {
            $stm->setFetchMode(PDO::FETCH_NUM);

            while ($row = $stm->fetch()) {
                /** @var array<int, float|int|string|null> $row */
                yield $row;
            }
        }
    }

    protected function tryProcess(QueryParamDTO $queryParam): IPDOResult
    {
        try {
            return $this->process($queryParam);
        } catch (\Throwable $e) {
            $this->lastStatus  = false;

            if (!($e instanceof \PDOException || $e instanceof IPDOException)) {
                throw $e;
            }

            $queryParam->query = Util::strLimit($queryParam->query, 500);

            $errorInfo = [
                'query_param' => (array)$queryParam,
            ];

            if ($e instanceof IPDOException) {
                throw new IPDOException($errorInfo + $e->getError());
            } else {
                /** @var \PDOException $e */
                throw new IPDOException($errorInfo + [
                    'message'          => $e->getMessage(),
                    'code'             => $e->getCode(),
                    'exception_object' => $e,
                ]);
            }
        }
    }

    /**
     * @throws IPDOException
     */
    protected function process(QueryParamDTO $queryParam): IPDOResult
    {
        $this->connectDB();

        // подготовка запроса
        $stm = $this->connect->prepare($queryParam->query);

        if ($stm === false) {
            throw new IPDOException([
                'message' => 'PDO::prepare return false',
                'PDO' => [
                    'error_info' => $this->connect->errorInfo(),
                ],
            ]);
        }

        // Устанавливаем параметры к запросу
        $this->setBindParams($stm, $queryParam);

        // выполнить запрос
        if (!$stm->execute()) {
            throw new IPDOException([
                'message' => 'PDOStatement::execute return false',
                'PDOStatement' => [
                    'error_info'        => $stm->errorInfo(),
                    'debug_dump_params' => $this->getDebugDumpParams($stm),
                ]
            ]);
        }

        // 

        $this->defineLastInsertID();
        return new IPDOResult(
            $stm,
            $this->countTouch = $stm->rowCount(),
            $this->lastInsertID,
            $this->rawLastInsertID
        );
    }

    /**
     * @throws \PDOException
     * @phpstan-assert !null $this->connect
     */
    abstract protected function connectDB(): void;

    protected function getDebugDumpParams(PDOStatement $stm): string
    {
        \ob_start();
        $stm->debugDumpParams();
        return \strval(\ob_get_clean());
    }

    /**
     * @param PDOStatement $stm
     */
    protected function setBindParams(PDOStatement $stm, QueryParamDTO $queryParam): void
    {
        /** @var array<string,TYPE_PARAM> $values */
        $values = &$queryParam->values;
        // &$val требование от bindParam https://www.php.net/manual/ru/pdostatement.bindparam.php#98145
        foreach ($values as $key => &$val) {
            $mask = ':' . $key;
            $type = \gettype($val);
            if ('object' === $type && $val instanceof ByteParamDTO) {
                $val = $val->getValue();
                $stm->bindParam($mask, $val, PDO::PARAM_LOB);
            } elseif ('boolean' === $type) {
                /** @var bool $val */

                $stm->bindParam($mask, $val, PDO::PARAM_BOOL);
            } elseif ('integer' === $type || 'string' === $type) {
                /** @var int|string $val */

                if (Util::isIntPHP($val)) {
                    $val = \intval($val);
                    $stm->bindParam($mask, $val, PDO::PARAM_INT);
                } else {
                    $stm->bindParam($mask, $val, PDO::PARAM_STR);
                }
            } elseif (null === $val) {
                $stm->bindParam($mask, $val, PDO::PARAM_NULL);
            } else {
                // @phpstan-ignore-next-line до else доходят только float (gettype() вернёт 'double'); PHPStan не сужает ref-переменную по $type из gettype()
                $val = (string)$val;
                $stm->bindParam($mask, $val, PDO::PARAM_STR);
            }
        }
    }

    protected function defineLastInsertID(): void
    {
        if (null === $this->connect) {
            $this->lastInsertID = -1;
            return;
        }
        try {
            $id = $this->connect->lastInsertId();
        } catch (\Throwable $e) {
            $this->lastInsertID = -1;
            return;
        }
        if ($id === false) {
            $this->lastInsertID = -1;
            return;
        }
        $this->rawLastInsertID = $id;
        if (Util::isNumeric($id)) {
            $this->lastInsertID = \intval($id);
            return;
        }
        // lastInsertId может вернуть строку, представляющую последнее значение
        $this->lastInsertID = -1;
    }
}
