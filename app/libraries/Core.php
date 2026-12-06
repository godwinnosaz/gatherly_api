<?php
  
  /*
   * App Core Class
   * Creates URL & loads core controller
   * URL FORMAT - /controller/method/params
   */

  class Core {
     protected $currentController = 'Home';
    protected $currentMethod = 'index';
    protected $params = [];

    public function __construct(){

      try {
        $url = $this->getUrl();
        
        // Handle /api/ prefix
        if (isset($url[0]) && strtolower($url[0]) === 'api') {
          unset($url[0]);
          $url = array_values($url);
        }

        if (isset($url[0])) {
          $controllerName = ucwords($url[0]);
          if (!file_exists('../app/controllers/' . $controllerName . '.php')) {
            ResponseHelper::error('Route not found', 404);
          }
          $this->currentController = $controllerName;
          unset($url[0]);
        }
        require_once '../app/controllers/'. $this->currentController . '.php';
        $this->currentController = new $this->currentController;
  
        $httpMethod = strtoupper($_SERVER['REQUEST_METHOD'] ?? 'GET');

        if(isset($url[1])){
          $requestedMethod = $url[1];
          $resolved = self::resolveAction($this->currentController, $requestedMethod, $httpMethod);

          if ($resolved !== null) {
            $this->currentMethod = $resolved;
            unset($url[1]);
          } else {
            ResponseHelper::error('Route not found', 404);
          }
        } else {
          $this->currentMethod = self::resolveAction($this->currentController, null, $httpMethod);
        }
  
        //Get params
        $this->params = $url ? array_values($url) : [];
        call_user_func_array([$this->currentController, $this->currentMethod], $this->params); 
    } catch (Error $e) {
      error_log('Core error: ' . $e->getMessage());
      ResponseHelper::error('An internal server error occurred. Please try again later.', 500);
        
    } catch (Exception $e) {
      error_log('Core exception: ' . $e->getMessage());
      ResponseHelper::error('An internal server error occurred. Please try again later.', 500);
    }
    
        
    }

    public static function isActionOnController($controller, $method)
    {
      $className = is_object($controller) ? get_class($controller) : (string)$controller;
      if ($className === '' || !is_string($method) || strpos($method, '__') === 0 || !method_exists($className, $method)) {
        return false;
      }

      $reflection = new ReflectionMethod($className, $method);
      return $reflection->isPublic()
        && strtolower($reflection->getDeclaringClass()->getName()) === strtolower($className);
    }

    protected function isControllerAction($method)
    {
      return self::isActionOnController($this->currentController, $method);
    }

    public static function resolveAction($controller, $requestedMethod = null, $httpMethod = 'GET')
    {
      if ($requestedMethod !== null && $requestedMethod !== '') {
        $camelMethod = preg_replace_callback('/-([a-z])/', function ($matches) {
          return strtoupper($matches[1]);
        }, $requestedMethod);

        if (self::isActionOnController($controller, $requestedMethod)) {
          return $requestedMethod;
        } elseif ($camelMethod && self::isActionOnController($controller, $camelMethod)) {
          return $camelMethod;
        }
        return null;
      }

      $httpMethod = strtoupper($httpMethod ?? 'GET');
      if ($httpMethod === 'POST' && self::isActionOnController($controller, 'create')) {
        return 'create';
      }

      return 'index';
    }

    public function getUrl(){
      if(isset($_GET['url'])){
        $url = rtrim($_GET['url'], '/');
        $url = filter_var($url, FILTER_SANITIZE_URL);
        $url = explode('/', $url);
        return $url;
      }
    } 
  } 
  
?> 
