<?php

namespace App\Database;
use PDO;

use App\Database\Connection as Connection;
use App\Database\Cache;

class QueryBuilder {
    protected $table;
    protected $select = '*';
    protected $joins = [];
    protected $where = [];
    protected $orderBy;

    protected $groupBy;
    protected $limit;
    protected $offset;
    protected $insertValues = [];
    protected $updateValues = [];
    protected $deleteFlag = false;

    protected $fetchAll = false;

    protected $getQuery = false;
    protected $params = []; // For prepared statement parameters
    protected $useCache = false;
    protected $cacheTtl = 300; // 5 minutes
    protected $disableSoftDelete = false; // Flag to disable soft delete check

    protected $pdo;

    public function __construct()
    {
        // Lazy loading - connection will be established when needed
        $this->pdo = null;
    }

    private function getConnection()
    {
        if ($this->pdo === null) {
            $database = Connection::getInstance();
            $this->pdo = $database->getPdo();
        }
        return $this->pdo;
    }

    public function table($table) {
        $this->table = $table;
        return $this;
    }

    public function select($columns) {
        $this->select = is_array($columns) ? implode(', ', $columns) : $columns;
        return $this;
    }

    public function join($table, $first, $operator, $second, $type = 'INNER', $secondOn=false) {
        if (is_string($second)) {
            $paramName = ':param_' . count($this->params);
            $join = "$type JOIN $table ON $first $operator $paramName";
            $this->params[$paramName] = $second;
        } else {
            $join = "$type JOIN $table ON $first $operator $second";
        }

        if(!$secondOn) {
            $this->joins[] = $join;
        } else {
            if (is_array($secondOn) && count($secondOn) == 2) {
                $paramName1 = ':param_' . count($this->params);
                $paramName2 = ':param_' . (count($this->params) + 1);
                $this->joins[] = $join . " AND $paramName1 = $paramName2";
                $this->params[$paramName1] = $secondOn[0];
                $this->params[$paramName2] = $secondOn[1];
            } else {
                $this->joins[] = $join . " AND $secondOn";
            }
        }
        return $this;
    }

    public function where($column= "id", $operator= '=', $value= '1') {
        // Handle NULL values specially
        if ($value === null) {
            if (strtoupper($operator) === '=' || strtoupper($operator) === 'IS') {
                $this->where[] = "$column IS NULL";
            } elseif (strtoupper($operator) === '!=' || strtoupper($operator) === 'IS NOT') {
                $this->where[] = "$column IS NOT NULL";
            } else {
                $paramName = ':param_' . count($this->params);
                $this->where[] = "$column $operator $paramName";
                $this->params[$paramName] = $value;
            }
        } else {
            $paramName = ':param_' . count($this->params);
            $this->where[] = "$column $operator $paramName";
            $this->params[$paramName] = $value;
        }
        return $this;
    }

    public function orderBy($column, $direction = 'ASC') {
        $this->orderBy = "$column $direction";
        return $this;
    }

    public function groupBy($column) {
        $this->groupBy = "$column";
        return $this;
    }

    public function limit($limit) {
        $this->limit = $limit;
        return $this;
    }

    public function offset($offset) {
        $this->offset = $offset;
        return $this;
    }

    public function insert($values) {
        $this->insertValues = $values;
        return $this;
    }

    public function update($values) {
        $this->updateValues = $values;
        return $this;
    }

    public function delete() {
        $this->deleteFlag = true;
        return $this;
    }

    public function getAll()
    {
        $this->fetchAll = true;
        $this->getQuery = true;
        return $this;
    }

    public function cache($ttl = null)
    {
        // Check if cache is enabled globally
        $cacheEnabled = (($_ENV['CACHE_ENABLED'] ?? 'true') === 'true');
        if (!$cacheEnabled) {
            $this->useCache = false;
            return $this;
        }
        
        $this->useCache = true;
        if ($ttl !== null) {
            $this->cacheTtl = $ttl;
        }
        return $this;
    }

    public function noCache()
    {
        $this->useCache = false;
        return $this;
    }

    public function withoutSoftDelete()
    {
        $this->disableSoftDelete = true;
        return $this;
    }

    public function get()
    {
        $this->fetchAll = false;
        $this->getQuery = true;
        return $this;
    }

    public function execute() {
        $sql = '';

        if ($this->insertValues) {
            // Prepare INSERT statement with placeholders
            $columns = array_keys($this->insertValues);
            $placeholders = array_map(function($col) {
                return ':' . $col;
            }, $columns);

            $sql = "INSERT INTO $this->table (" . implode(', ', $columns) . ") VALUES (" . implode(', ', $placeholders) . ")";

            $statement = $this->getConnection()->prepare($sql);
            foreach ($this->insertValues as $column => $value) {
                $statement->bindValue(':' . $column, $value);
            }

            $success = $statement->execute();
            return $success;

        } elseif ($this->updateValues) {
            // Prepare UPDATE statement with placeholders
            $setParts = [];
            foreach ($this->updateValues as $column => $value) {
                $setParts[] = "$column = :$column";
            }

            $sql = "UPDATE $this->table SET " . implode(', ', $setParts);

            if (!empty($this->where)) {
                $sql .= ' WHERE ' . implode(' AND ', $this->where);
            }

            $statement = $this->pdo->prepare($sql);

            // Bind update values
            foreach ($this->updateValues as $column => $value) {
                $statement->bindValue(':' . $column, $value);
            }

            // Bind where parameters
            foreach ($this->params as $param => $value) {
                $statement->bindValue($param, $value);
            }

            $success = $statement->execute();
            return $success;

        } elseif ($this->deleteFlag) {
            $sql = "DELETE FROM $this->table";
            if (!empty($this->where)) {
                $sql .= ' WHERE ' . implode(' AND ', $this->where);
            }

            $statement = $this->pdo->prepare($sql);

            // Bind where parameters
            foreach ($this->params as $param => $value) {
                $statement->bindValue($param, $value);
            }

            $success = $statement->execute();
            return $success;

        } else {
            // SELECT query
            $sql = "SELECT $this->select FROM $this->table";

            foreach ($this->joins as $join) {
                $sql .= " $join";
            }

            // Add soft delete condition (only if not disabled)
            if (!$this->disableSoftDelete) {
                $paramName = ':param_' . count($this->params);
                $this->where[] = "$this->table.deleted_at IS NULL";
            }

            if (!empty($this->where)) {
                $sql .= ' WHERE ' . implode(' AND ', $this->where);
            }

            if ($this->groupBy) {
                $sql .= " GROUP BY $this->groupBy";
            }

            if ($this->orderBy) {
                $sql .= " ORDER BY $this->orderBy";
            }

            if ($this->limit) {
                $sql .= " LIMIT $this->limit";
                if (isset($this->offset) && $this->offset > 0) {
                    $sql .= " OFFSET {$this->offset}";
                }
            }

            if($this->getQuery) {
                // Generate cache key from query
                $cacheKey = null;
                if ($this->useCache) {
                    $cacheKey = md5($sql . serialize($this->params));
                    $cachedResult = Cache::get($cacheKey);
                    if ($cachedResult !== null) {
                        return $cachedResult;
                    }
                }

                $statement = $this->getConnection()->prepare($sql);

                // Bind all parameters
                foreach ($this->params as $param => $value) {
                    $statement->bindValue($param, $value);
                }

                $success = $statement->execute();

                if (!$success) {
                    $errorInfo = $statement->errorInfo();
                    return "Error : " . $errorInfo[2];
                }

                $result = $this->fetchAll ?
                    $statement->fetchAll(PDO::FETCH_OBJ) :
                    $statement->fetch(PDO::FETCH_OBJ);

                // Cache the result if caching is enabled
                if ($this->useCache && $cacheKey !== null) {
                    Cache::set($cacheKey, $result, $this->cacheTtl);
                }

                return $result;
            }
        }

        // Reset query state after execution
        $this->reset();
    }

    private function reset() {
        // Don't reset table and select as they might be reused
        // Reset other query building state
        $this->where = [];
        $this->joins = [];
        $this->params = [];
        $this->orderBy = null;
        $this->groupBy = null;
        $this->limit = null;
        $this->offset = null;
        $this->insertValues = [];
        $this->updateValues = [];
        $this->deleteFlag = false;
        $this->fetchAll = false;
        $this->getQuery = false;
        $this->useCache = false;
        $this->cacheTtl = 300;
        $this->disableSoftDelete = false;
    }

}
