<?php 
/*
*PDO Database Class
*Connect to database
*Create prepare statements
*Bind values
*Return rows and results
*/


class Database {
    private $host = DB_HOST;
    private $user = DB_USER;
    private $pass = DB_PASS;
    private $dbname = DB_NAME;

    private static $sharedPdo = null;
    private $dbh;
    private $stmt;
    private $error;

    private function safeErrorMessage()
    {
        error_log('Database error: ' . $this->error);
        return 'Database operation failed';
    }

    public function __construct(){
        $missingConfig = [];
        foreach (['DB_HOST' => $this->host, 'DB_NAME' => $this->dbname, 'DB_USER' => $this->user] as $name => $value) {
            if (!is_string($value) || trim($value) === '') {
                $missingConfig[] = $name;
            }
        }
        if ($missingConfig) {
            error_log('Database configuration is incomplete; missing: ' . implode(', ', $missingConfig));
            if (class_exists('ResponseHelper')) {
                ResponseHelper::error('Database configuration is incomplete', 500);
            }
            throw new RuntimeException('Database configuration is incomplete');
        }

        // Reuse shared PDO connection within the same HTTP request lifecycle
        if (self::$sharedPdo instanceof PDO) {
            $this->dbh = self::$sharedPdo;
            return;
        }

        // Set DSN
        $dsn = 'mysql:host=' . $this->host. ';dbname=' . $this->dbname;

        // Never use persistent connections on shared hosting (exhausts max_user_connections)
        $options = array(
            PDO::ATTR_PERSISTENT => false,
            PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION
        );

        //Create PDO instance
        try {
            $this->dbh = new PDO($dsn, $this->user, $this->pass, $options);
            self::$sharedPdo = $this->dbh;
        } catch (PDOException $e) {
            $this->error = $e->getMessage();
            error_log('Database connection failed: ' . $this->error);
            if (class_exists('ResponseHelper')) {
                ResponseHelper::error('Database connection failed', 500);
            }
            header('Content-Type: application/json');
            http_response_code(500);
            echo json_encode(['status' => false, 'message' => 'Database connection failed']);
            exit;
        }
    }
     public function handleResponse($data)
    {
        try {
            // Ensure that 'status' and 'message' keys exist in the data array
            if (!isset($data['status_code']) || !isset($data['status']) || !isset($data['message'])) {
                throw new Exception("Invalid input data. 'status' and 'message' keys are required.");
            }

            // Prepare the response
            $response = [
                'status' => $data['status'],
                'message' => $data['message'],
            ];

            // Set the content type to JSON
            http_response_code($data['status_code']);
            header('Content-Type: application/json');

            // Encode the response as JSON and print it
            print_r(json_encode($response));
        } catch (Exception $e) {
            // Catch any exception and return an error response
            $errorResponse = [
                'status' => 'false',
                'message' => 'An error occurred: ' . $e->getMessage(),
            ];

            // Set the content type to JSON and return the error response
             http_response_code(401);
            header('Content-Type: application/json');
            print_r(json_encode($errorResponse));
        } catch (PDOException $e) {
            // Catch any database-related exception (PDOException)
            $errorResponse = [
                'status' => 'false',
                'message' => 'Database error occurred: ' . $e->getMessage(),
                
            ];

            // Set the content type to JSON and return the error response
             http_response_code(401);
            header('Content-Type: application/json');
            print_r(json_encode($errorResponse));
        } catch (Error $e) {
            // Catch any fatal PHP error and return an error response
            $errorResponse = [
                'status' => 'false',
                'message' => 'A system error occurred: ' . $e->getMessage(),
            ];

            // Set the content type to JSON and return the error response
             http_response_code(401);
            header('Content-Type: application/json');
            print_r(json_encode($errorResponse));
        }
    }
    

    //Prepare Statement
    public function query($sql){
        
        try {
            $this-> stmt = $this->dbh->prepare($sql);
        } catch (PDOException $e) {
            $this->error = $e->getMessage();

            $res = ['status_code' => 500,'status' => false, 'message' => $this->safeErrorMessage()];
           $this->handleResponse($res);
          exit;
        }
    }


    //Bind values
    public function bind($param, $value, $type= null){
        // Convert arrays/objects to JSON string before binding
        if (is_array($value) || is_object($value)) {
            $value = json_encode($value);
            $type = PDO::PARAM_STR;
        }

        if(is_null($type)){
            switch(true){
                case is_int($value):
                    $type = PDO::PARAM_INT;
                    break;
                case is_bool($value):
                    $type = PDO::PARAM_BOOL;
                    break;
                case is_null($value):
                    $type = PDO::PARAM_NULL;
                    break;
               default:
                    $type = PDO::PARAM_STR;
            }
        }

        

        try {
            $this->stmt->bindValue($param, $value, $type);
        } catch (PDOException $e) {
            $this->error = $e->getMessage();

            $res = ['status_code' => 500,'status' => false, 'message' => $this->safeErrorMessage()];
           $this->handleResponse($res);
          exit;
        }
    }

    //Execute the prepared stateent
    public function execute(){
       

        try {
            return  $this->stmt->execute();
        } catch (PDOException $e) {
            $this->error = $e->getMessage();

            $res = ['status_code' => 500,'status' => false, 'message' => $this->safeErrorMessage()];
           $this->handleResponse($res);
          exit;
        }

    }

    //Get result set as array of objects
    public function resultSet(){
     
        try {
            $this->execute();
            return $this->stmt->fetchAll(PDO::FETCH_OBJ);
        } catch (PDOException $e) {
            $this->error = $e->getMessage();

            $res = ['status_code' => 500,'status' => false, 'message' => $this->safeErrorMessage()];
           $this->handleResponse($res);
          exit;
        }
    }

    // Get single record as object
    public function single(){
       

        
        try {
            $this->execute();
            return $this->stmt->fetch(PDO::FETCH_OBJ);
        } catch (PDOException $e) {
            $this->error = $e->getMessage();

            $res = ['status_code' => 500,'status' => false, 'message' => $this->safeErrorMessage()];
           $this->handleResponse($res);
          exit;
        }
    }
      public function lastInsertId() {
           try {
             return $this->dbh->lastInsertId();
        } catch (PDOException $e) {
            $this->error = $e->getMessage();

            $res = ['status_code' => 500,'status' => false, 'message' => $this->safeErrorMessage()];
           $this->handleResponse($res);
          exit;
        }
       
    }

    public function rowCount(){
       
        try {
            return $this->stmt->rowCount();
        } catch (PDOException $e) {
            $this->error = $e->getMessage();

            $res = ['status_code' => 500,'status' => false, 'message' => $this->safeErrorMessage()];
           $this->handleResponse($res);
          exit;
        }
    }

    public function beginTransaction()
    {
        return $this->dbh->beginTransaction();
    }

    public function commit()
    {
        return $this->dbh->commit();
    }

    public function rollBack()
    {
        if ($this->dbh->inTransaction()) {
            return $this->dbh->rollBack();
        }
        return false;
    }

    public function inTransaction()
    {
        return $this->dbh->inTransaction();
    }

    public function queryStrict($sql)
    {
        $this->stmt = $this->dbh->prepare($sql);
    }

    public function bindStrict($param, $value, $type = null)
    {
        if (is_array($value) || is_object($value)) {
            $value = json_encode($value);
            $type = PDO::PARAM_STR;
        }

        if ($type === null) {
            if (is_int($value)) {
                $type = PDO::PARAM_INT;
            } elseif (is_bool($value)) {
                $type = PDO::PARAM_BOOL;
            } elseif ($value === null) {
                $type = PDO::PARAM_NULL;
            } else {
                $type = PDO::PARAM_STR;
            }
        }

        $this->stmt->bindValue($param, $value, $type);
    }

    public function singleStrict()
    {
        $this->stmt->execute();
        return $this->stmt->fetch(PDO::FETCH_OBJ);
    }

    public function resultSetStrict()
    {
        $this->stmt->execute();
        return $this->stmt->fetchAll(PDO::FETCH_OBJ);
    }

    public function executeStrict()
    {
        return $this->stmt->execute();
    }

    public function rowCountStrict()
    {
        return $this->stmt->rowCount();
    }

}
        

?>
