<?php
/*
 *Base Controller
 *Loads the modals and views
*/

class Controller
{
    protected $userModel;
    protected $auth_header;

    protected $serverKey;
    protected $clientHints;
    protected $fcmServerKey;
    protected $projectId;
    protected $serviceAccount;
    private $authenticatedContext;
    private $subscriptionAccessChecked = false;
    protected $platformUserModel;
    protected $authSessionModel;
    protected $auditService;
    private $authenticatedPlatformContext;
    public function __construct()
    {
        $this->userModel = $this->model('User');
        $this->projectId = PID;
        $this->serviceAccount = $GLOBALS['fcmServiceAccount'];
        $this->serverKey = JWT_SECRET;
        if (empty($this->serverKey) || (defined('APP_ENV') && APP_ENV !== 'local' && $this->serverKey === 'gatherly_local_dev_secret')) {
            error_log('JWT_SECRET is not configured');
            ResponseHelper::error('Server authentication is not configured', 500);
        }
    }

    public function model($model)
    {
        // Require model file
        require_once '../app/models/' . $model . '.php';

        // Instantiate model
        return new $model();
    }

    // Load view
    public function view($view, $data = [])
    {
        // Check for view file
        if (file_exists('../app/views/' . $view . '.php')) {
            require_once '../app/views/' . $view . '.php';
        } else {
            // View does not exist
            error_log('Missing view: ' . $view);
            ResponseHelper::error('View not found', 404);
        }
    }
public function getAccessToken() {
    // Helper: base64 URL encoding
    $base64UrlEncode = function ($data) {
        return rtrim(strtr(base64_encode($data), '+/', '-_'), '=');
    };

    // Header
    $jwtHeader = $base64UrlEncode(json_encode([
        "alg" => "RS256",
        "typ" => "JWT"
    ]));

    $now = time();
    // Claims
    $jwtClaim = $base64UrlEncode(json_encode([
        "iss" => $GLOBALS['fcmServiceAccount']['client_email'],
        "scope" => "https://www.googleapis.com/auth/firebase.messaging",
        "aud" => $GLOBALS['fcmServiceAccount']['token_uri'],
        "exp" => $now + 3600, // expires in 1 hour
        "iat" => $now
    ]));
    
    // echo json_encode($GLOBALS['fcmServiceAccount']);exit;

    // Sign
    $privateKey = openssl_pkey_get_private($GLOBALS['fcmServiceAccount']['private_key']);
    if (!$privateKey) {
        return new Exception("Invalid private key format");
    }
    openssl_sign($jwtHeader . "." . $jwtClaim, $signature, $privateKey, "sha256WithRSAEncryption");
    $jwtSignature = $base64UrlEncode($signature);

    $jwt = $jwtHeader . "." . $jwtClaim . "." . $jwtSignature;

    // Exchange JWT for Access Token
    $ch = curl_init($GLOBALS['fcmServiceAccount']['token_uri']);
    curl_setopt($ch, CURLOPT_RETURNTRANSFER, true);
    curl_setopt($ch, CURLOPT_POST, true);
    curl_setopt($ch, CURLOPT_HTTPHEADER, ['Content-Type: application/x-www-form-urlencoded']);
    curl_setopt($ch, CURLOPT_POSTFIELDS, http_build_query([
        "grant_type" => "urn:ietf:params:oauth:grant-type:jwt-bearer",
        "assertion" => $jwt
    ]));

    $response = curl_exec($ch);
    if (curl_errno($ch)) {
        error_log('FCM access token cURL failed: ' . curl_error($ch));
        return false;
    }

    $httpStatus = curl_getinfo($ch, CURLINFO_HTTP_CODE);
    curl_close($ch);

    if ($httpStatus !== 200) {
        error_log("Google API error: HTTP {$httpStatus}");
        return false;
    }

    return json_decode($response, true);
}

    
    public function sendMessageToUser($deviceToken, $title, $body) {
        // echo 'hello';
        $accessToken = $this->getAccessToken()['access_token'];
        
        // print_r($accessToken);

        $url = FCM_PROJECT_URL;

        $message = [
            "message" => [
                "token" => $deviceToken,
                "notification" => [
                    "title" => $title,
                    "body" => $body
                ]
            ]
        ];

        $ch = curl_init($url);
        curl_setopt($ch, CURLOPT_RETURNTRANSFER, true);
        curl_setopt($ch, CURLOPT_HTTPHEADER, [
            "Authorization: Bearer $accessToken",
            "Content-Type: application/json"
        ]);
        curl_setopt($ch, CURLOPT_POST, true);
        curl_setopt($ch, CURLOPT_POSTFIELDS, json_encode($message));

        $response = curl_exec($ch);
        curl_close($ch);

        return $response;
    }
    
    
    
    
     private function sendFCMMessage($message) {
      $ch = curl_init(FCM_SEND_URL);
      curl_setopt($ch, CURLOPT_CUSTOMREQUEST, 'POST');
      curl_setopt($ch, CURLOPT_POSTFIELDS, json_encode($message));
      curl_setopt($ch, CURLOPT_RETURNTRANSFER, true);
      curl_setopt($ch, CURLOPT_HTTPHEADER, [
          'Content-Type: application/json',
          'Authorization: key=' . $this->fcmServerKey,
      ]);

      $response = curl_exec($ch);
      curl_close($ch);


      return $response;
  }



     // Send data to all users
     public function sendPushToAllUsers($title, $body) {
      $message = [
          'notification' => [
              'title' => $title,
              'body' => $body,
          ],
          'to' => '/topics/all',
      ];

       $this->sendFCMMessage($message);
  }

 
  public function sendPushToUser($title, $body, $deviceToken) {
    $message = [
        'notification' => [
            'title' => $title,
            'body' => $body,
        ],
        'to' => $deviceToken,
    ];

     $this->sendFCMMessage($message);
}

function vergeAuth($bearerToken, $secretKey, $payload) {
    // Convert payload to JSON
    $jsonPayload = json_encode($payload, JSON_UNESCAPED_SLASHES);

    // Sign with SHA512 using secret key
    $signature = hash_hmac('sha512', $jsonPayload, $secretKey);

    // Build headers
    return [
        "Authorization: Bearer " . $bearerToken,
        "Signature: " . $signature,
        "Content-Type: application/json"
    ];
}
public function vergeAuth_v13()
{
    
$curl = curl_init();

curl_setopt_array($curl, array(
  CURLOPT_URL => CORAL_PAY_URL_TESTDEV,
  CURLOPT_RETURNTRANSFER => true,
  CURLOPT_ENCODING => '',
  CURLOPT_MAXREDIRS => 10,
  CURLOPT_TIMEOUT => 0,
  CURLOPT_FOLLOWLOCATION => true,
  CURLOPT_HTTP_VERSION => CURL_HTTP_VERSION_1_1,
  CURLOPT_CUSTOMREQUEST => 'POST',
  CURLOPT_POSTFIELDS =>'{
"username": "'.round(CORAL_PAY_USERNAME).'", "password": "'.CORAL_PAY_PASSWORD.'", "TerminalId" : "1057PKG1"
}
',
  CURLOPT_HTTPHEADER => array(
    'Content-Type: application/json'
  ),
));

$response = curl_exec($curl);

curl_close($curl);
return $response;

  
}
public function generateTraceId()
{
    // Date part: YYYYMMDDHHMMSS  (14 digits)
    $datePart = date('YmdHis');  

    // Random 5 digits to make it unique
    $randomPart = mt_rand(10000, 99999);

    return $datePart . $randomPart; // total 19 digits
}

public function generateClientAssertion()
{
   
    // Timestamps
    $issuedAt = time();
    $expiry = $issuedAt + 3600; // expires in 1 hour

    // Header
    $header = [
        'alg' => 'RS256',
        'typ' => 'JWT'
    ];

    // Payload
    $payload = [
        'iss' => 'https://api.paykingweb.com/',
        'sub' => FMBCLIENTID,
        'aud' => SAFEHAVEN_AUD, // e.g. https://api.safehavenmfb.com
        'iat' => $issuedAt,
        'exp' => $expiry
    ];

    // Encode base64 URL safe
    $base64UrlHeader = rtrim(strtr(base64_encode(json_encode($header)), '+/', '-_'), '=');
    $base64UrlPayload = rtrim(strtr(base64_encode(json_encode($payload)), '+/', '-_'), '=');

    // Create the signature using private key
    $privateKeyResource = openssl_pkey_get_private(SHPPRIVATE);
    if (!$privateKeyResource) {
        error_log('SafeHaven private key is not configured correctly');
        ResponseHelper::error('Payment credentials are not configured', 500);
    }

    $data = $base64UrlHeader . "." . $base64UrlPayload;
    openssl_sign($data, $signature, $privateKeyResource, OPENSSL_ALGO_SHA256);
    openssl_free_key($privateKeyResource);

    $base64UrlSignature = rtrim(strtr(base64_encode($signature), '+/', '-_'), '=');
    $jwt = $data . "." . $base64UrlSignature;

    return  json_encode([
        'status' => true,
        'client_assertion' => $jwt,
        'issued_at' => $issuedAt,
        'expires_at' => $expiry
    ]);
}

public function vergeAuth_v1()
{
    
$curl = curl_init();

curl_setopt_array($curl, array(
  CURLOPT_URL => CORAL_PAY_URL_GWAPI,
  CURLOPT_RETURNTRANSFER => true,
  CURLOPT_ENCODING => '',
  CURLOPT_MAXREDIRS => 10,
  CURLOPT_TIMEOUT => 0,
  CURLOPT_FOLLOWLOCATION => true,
  CURLOPT_HTTP_VERSION => CURL_HTTP_VERSION_1_1,
  CURLOPT_CUSTOMREQUEST => 'POST',
  CURLOPT_POSTFIELDS =>'{
"username": "'.CORAL_PAY_UR.'", "password": "'.CORAL_PAY_PW.'"
}
',
  CURLOPT_HTTPHEADER => array(
    'Content-Type: application/json'
  ),
));

$response = curl_exec($curl);

curl_close($curl);
return $response;

  
}




         public function setNotificationsxx($loginData)
  { 

        $data = [

          'headers' => $loginData['header'],
          'text' => $loginData['text'],
          'img' => $loginData['img'],
          'user_id' => $loginData['user_id']
        ];

    //   print_r(json_encode($data));
    //     exit;

        // Validate Name
        if (empty($data['headers'])) {
            ResponseHelper::error('enter headers', 200, ['status' => 'false']); // Legacy status format
        }
        if (empty($data['user_id'])) {
            ResponseHelper::error('enter user_id', 200, ['status' => 'false']);
        }
        if (empty($data['text'])) {
            ResponseHelper::error('enter text', 200, ['status' => 'false']);
        }
        if (empty($data['img'])) {
            $data['img'] = '';
        }


        if ($this->userModel->setNotifications($data)) {
            return true;
        } else {

            //email not found
            ResponseHelper::error('an error occured', 200, ['status' => 'false']);


        }
        ;



        //$resetPassword->
   

}

 public function verifyTransferPin2($tr_pin)
  {


    try {
      $userData = $this->RouteProtecion();
    } catch (UnexpectedValueException $e) {
      error_log('Transfer pin auth failure: ' . $e->getMessage());
      ResponseHelper::error('Invalid token', 401);
    }

    $user_id = $userData->user_id;
    $email = $userData->email;
     $data['otp'] = $this->generateNineDigitValue();
     
      $otp = password_hash($data['otp'], PASSWORD_DEFAULT);
      
     
    if($userData->transfer_pin == 0 || $userData->transfer_pin == "0"){
         ResponseHelper::error('Transfer pin not set', 404);
    }
    
    $sentData = $this->getData();
    $pin = $tr_pin;

    if (isset($pin) && !empty($pin)) {
       if (password_verify($pin, $userData->transfer_pin)) {
            $this->userModel->storeTransactionKey($otp, $user_id, $email);
             ResponseHelper::success('Pin validated', null, 200);
        }else{
             ResponseHelper::error('wrong pin', 404);
        }
     
    } else {
      ResponseHelper::error('invalid pin', 404);
    }
  }
  
  
// public function saveToS3Bucket2($data)
// {
//     $s3 = new Aws\S3\S3Client([
//         'version' => 'latest',
//         'region'  => 'us-east-1',
//         'credentials' => [
//             'key'    => S3KEY,
//             'secret' => S3SECRET,
//         ],
//     ]);

//     $bucket = S3BUCKET;
//     $new_image_names = [];

//     $extensions = ["jpeg", "png", "jpg"];
//     $types      = ["image/jpeg", "image/jpg", "image/png"];

//     foreach ($data as $field_name => $file_info) {

//         // Handle multiple files in same field
//         if (is_array($file_info['name'])) {
//             foreach ($file_info['name'] as $index => $name) {
//                 $img_name = $name;
//                 $img_type = $file_info['type'][$index];
//                 $tmp_name = $file_info['tmp_name'][$index];
//                 $img_ext  = strtolower(pathinfo($img_name, PATHINFO_EXTENSION));

//                 // Validate file type
//                 if (!in_array($img_ext, $extensions) || !in_array($img_type, $types)) {
//                     http_response_code(404);
//                     echo json_encode([
//                         'status'  => false,
//                         'message' => "Invalid file for $field_name[$index]. Allowed extensions: " . implode(', ', $extensions)
//                     ]);
//                     exit;
//                 }

//                 // Unique filename
//                 $new_img_name = time() . "_" . $img_name;
//                 $key = "uploads/" . $new_img_name;

//                 try {
//                     // Upload (no ACL)
//                     $s3->putObject([
//                         'Bucket'     => $bucket,
//                         'Key'        => $key,
//                         'SourceFile' => $tmp_name,
//                         'ContentType'=> $img_type
//                     ]);

//                     // Generate signed URL (valid 1 hour)
//                     $cmd = $s3->getCommand('GetObject', [
//                         'Bucket' => $bucket,
//                         'Key'    => $key
//                     ]);
//                     $request = $s3->createPresignedRequest($cmd, '+1 hour');
//                     $signedUrl = (string) $request->getUri();

//                     $new_image_names[$field_name][$index] = [
//                         'original_name' => $img_name,
//                         's3_key'        => $key,
//                         'signed_url'    => $signedUrl
//                     ];

//                 } catch (\Exception $e) {
//                     http_response_code(404);
//                     echo json_encode([
//                         'status'  => false,
//                         'message' => "Upload failed for $field_name[$index]: " . $e->getMessage()
//                     ]);
//                     exit;
//                 }
//             }
//         }
//         // Handle single file
//         else {
//             $img_name = $file_info['name'];
//             $img_type = $file_info['type'];
//             $tmp_name = $file_info['tmp_name'];
//             $img_ext  = strtolower(pathinfo($img_name, PATHINFO_EXTENSION));

//             if (!in_array($img_ext, $extensions) || !in_array($img_type, $types)) {
//                 http_response_code(404);
//                 echo json_encode([
//                     'status'  => false,
//                     'message' => "Invalid file for $field_name. Allowed extensions: " . implode(', ', $extensions)
//                 ]);
//                 exit;
//             }

//             $new_img_name = time() . "_" . $img_name;
//             $key = "uploads/" . $new_img_name;

//             try {
//                 $s3->putObject([
//                     'Bucket'     => $bucket,
//                     'Key'        => $key,
//                     'SourceFile' => $tmp_name,
//                     'ContentType'=> $img_type
//                 ]);

//                 // Generate signed URL
//                 $cmd = $s3->getCommand('GetObject', [
//                     'Bucket' => $bucket,
//                     'Key'    => $key
//                 ]);
//                 $request = $s3->createPresignedRequest($cmd, '+7 days');
//                 $signedUrl = (string) $request->getUri();

//                 $new_image_names[$field_name] = $signedUrl;

//             } catch (\Exception $e) {
//                 http_response_code(404);
//                 echo json_encode([
//                     'status'  => false,
//                     'message' => "Upload failed for $field_name: " . $e->getMessage()
//                 ]);
//                 exit;
//             }
//         }
//     }

//     return $new_image_names;
// }
public function saveMultipleToS3Bucket($data) {
        $new_image_names = [];
        $extensions = ["jpeg", "png", "jpg"];
        $types      = ["image/jpeg", "image/jpg", "image/png"];

        foreach ($data as $field_name => $file_info) {
            // Handle multiple files
            if (is_array($file_info['name'])) {
                foreach ($file_info['name'] as $index => $name) {
                    $result = $this->uploadSingleFile(
                        $file_info['name'][$index],
                        $file_info['type'][$index],
                        $file_info['tmp_name'][$index],
                        $extensions,
                        $types,
                        "$field_name[$index]"
                    );

                    if ($result['success']) {
                        $proxyUrl = $this->buildProxyUrl($result['s3_key']);
                        $new_image_names[$field_name][$index] = [
                            'original_name' => $name,
                            's3_key'        => $result['s3_key'],
                            'proxy_url'     => $proxyUrl
                        ];
                    } else {
                        return $result;
                    }
                }
            } 
            // Handle single file
            else {
                $result = $this->uploadSingleFile(
                    $file_info['name'],
                    $file_info['type'],
                    $file_info['tmp_name'],
                    $extensions,
                    $types,
                    $field_name
                );

                    // echo json_encode($result);exit;
                if ($result['success']) {
                    $new_image_names[$field_name] = [
                        'original_name' => $file_info['name'],
                        's3_key'        => $result['s3_key'],
                        'proxy_url'     => $this->buildProxyUrl($result['s3_key'])
                    ];
                } else {
                    return $result;
                }
            }
        }

        return $new_image_names[$field_name];
    }

    /**
     * Upload a single file to S3
     */
    private function uploadSingleFile($name, $type, $tmp_name, $extensions, $types, $field_identifier) {
          if (!$this->s3) {   // ensure client is initialized
        $this->s3 = new Aws\S3\S3Client([
            'version' => 'latest',
            'region'  => 'us-east-1',
            'credentials' => [
                'key'    => S3KEY,
                'secret' => S3SECRET,
            ],
        ]);
    }
        $img_ext = strtolower(pathinfo($name, PATHINFO_EXTENSION));

        if (!in_array($img_ext, $extensions) || !in_array($type, $types)) {
            return [
                'success' => false,
                'message' => "Invalid file for $field_identifier. Allowed: " . implode(', ', $extensions)
            ];
        }

        $new_img_name = time() . "_" . uniqid() . "." . $img_ext;
        $key = "uploads/" . $new_img_name;

        try {
            $this->s3->putObject([
                'Bucket'     => S3BUCKET,
                'Key'        => $key,
                'SourceFile' => $tmp_name,
                'ContentType'=> $type
                // No ACL → stays private
            ]);

            return [
                'success' => true,
                's3_key'  => $key
            ];

        } catch (\Exception $e) {
            error_log("S3 upload failed for {$field_identifier}: " . $e->getMessage());
            return [
                'success' => false,
                'message' => "Upload failed for $field_identifier"
            ];
        }
    }

    /**
     * Build permanent proxy URL
     */
    private function buildProxyUrl($s3_key) {
        $base_url = $_SERVER['REQUEST_SCHEME'] . '://' . $_SERVER['HTTP_HOST'];
        return $base_url . "/users/imageProxy?key=" . urlencode($s3_key);
    }

    /**
     * Generate fresh signed URL from S3 key
     */
    public function getProxyUrl($s3_key, $expires = '+1 hour') {
          if (!$this->s3) {   // ensure client is initialized
        $this->s3 = new Aws\S3\S3Client([
            'version' => 'latest',
            'region'  => 'us-east-1',
            'credentials' => [
                'key'    => S3KEY,
                'secret' => S3SECRET,
            ],
        ]);
        $this->bucket = S3BUCKET;
    }
    
        try {
            $this->s3->headObject([
                'Bucket' => $this->bucket,
                'Key'    => $s3_key
            ]);

            $cmd = $this->s3->getCommand('GetObject', [
                'Bucket' => $this->bucket,
                'Key'    => $s3_key
            ]);

            $request = $this->s3->createPresignedRequest($cmd, $expires);
            return (string)$request->getUri();

        } catch (\Exception $e) {
            return false;
        }
    }

    /**
     * Controller method: Proxy endpoint
     */
    public function imageProxy() {
        $s3_key = $_GET['key'] ?? null;

        if (empty($s3_key)) {
            ResponseHelper::error('Missing S3 key', 400);
        }

        $url = $this->getProxyUrl($s3_key);

        if (!$url) {
            ResponseHelper::error('File not found', 404);
        }

        header("Location: " . $url);
        exit;
    }
  
//   public function saveMultipleToS3Bucket2($data)
// {
   
//     $uploaded_files = [];

//     $extensions = ["jpeg", "png", "jpg"];
//     $types      = ["image/jpeg", "image/jpg", "image/png"];

//     foreach ($data as $field_name => $file_info) {

//         // Handle multiple files
//         if (is_array($file_info['name'])) {
//             foreach ($file_info['name'] as $index => $name) {
//                 $ext  = strtolower(pathinfo($name, PATHINFO_EXTENSION));
//                 $type = $file_info['type'][$index];
//                 $tmp  = $file_info['tmp_name'][$index];

//                 if (!in_array($ext, $extensions) || !in_array($type, $types)) {
//                     return [
//                         'status'  => false,
//                         'message' => "Invalid file for $field_name[$index]. Allowed: " . implode(', ', $extensions)
//                     ];
//                 }

//                 $new_name = time() . "_" . uniqid() . "." . $ext;
//                 $key = "uploads/" . $new_name;

//                 try {
//                     $s3->putObject([
//                         'Bucket'     => $bucket,
//                         'Key'        => $key,
//                         'SourceFile' => $tmp,
//                         'ContentType'=> $type
//                         // No ACL → objects stay private
//                     ]);

//                     $proxyUrl = $_SERVER['REQUEST_SCHEME'] . '://' . $_SERVER['HTTP_HOST'] . "/api/image-proxy.php?key=" . urlencode($key);

//                     $uploaded_files[$field_name][$index] = [
//                         'original_name' => $name,
//                         's3_key'        => $key,
//                         'proxy_url'     => $proxyUrl
//                     ];

//                 } catch (\Exception $e) {
//                     return [
//                         'status'  => false,
//                         'message' => "Upload failed for $field_name[$index]: " . $e->getMessage()
//                     ];
//                 }
//             }
//         }
//         // Handle single file
//         else {
//             $name = $file_info['name'];
//             $ext  = strtolower(pathinfo($name, PATHINFO_EXTENSION));
//             $type = $file_info['type'];
//             $tmp  = $file_info['tmp_name'];

//             if (!in_array($ext, $extensions) || !in_array($type, $types)) {
//                 return [
//                     'status'  => false,
//                     'message' => "Invalid file for $field_name. Allowed: " . implode(', ', $extensions)
//                 ];
//             }

//             $new_name = time() . "_" . uniqid() . "." . $ext;
//             $key = "uploads/" . $new_name;

//             try {
//                 $s3->putObject([
//                     'Bucket'     => $bucket,
//                     'Key'        => $key,
//                     'SourceFile' => $tmp,
//                     'ContentType'=> $type
//                 ]);

//                 $proxyUrl = $_SERVER['REQUEST_SCHEME'] . '://' . $_SERVER['HTTP_HOST'] . "/api/image-proxy.php?key=" . urlencode($key);

//                 $uploaded_files[$field_name] = [
//                     'original_name' => $name,
//                     's3_key'        => $key,
//                     'proxy_url'     => $proxyUrl
//                 ];

//             } catch (\Exception $e) {
//                 return [
//                     'status'  => false,
//                     'message' => "Upload failed for $field_name: " . $e->getMessage()
//                 ];
//             }
//         }
//     }

//     return [
//         'status' => true,
//         'files'  => $uploaded_files
//     ];
// }


public function createVirtualAcc($tkn)
{
    
      try {
            $userData = $this->RouteProtecion();
        } catch (UnexpectedValueException $e) {
            error_log('Virtual account auth failure: ' . $e->getMessage());
            ResponseHelper::error('Invalid token', 401);
        }

        $loginData = $this->getData();
        
        $userData2 = $this->userModel->getUserByid2($userData->user_id);
    
$url = HYDROGEN_PAY_URL_VIRTUAL_ACCOUNT;
$url2 = HYDROGEN_PAY_URL_VIRTUAL_ACCOUNT_QA;

$headers = [
    'Authorization: ' . AUTHTOKEN,
    'Content-Type: application/json'
];

$data = [
    "accountLabel" => $userData2->fullname,
    "nin" => $userData->nin_no,
    //  "bvn" => $this->generateElevenDigitValue(),
    "phoneNumber" => $userData->phone,
    "email" => $userData->email
];
// print_r(json_encode($data));exit;
$ch = curl_init($url);

curl_setopt($ch, CURLOPT_RETURNTRANSFER, true);
curl_setopt($ch, CURLOPT_HTTPHEADER, $headers);
curl_setopt($ch, CURLOPT_POSTFIELDS, json_encode($data));
curl_setopt($ch, CURLOPT_CUSTOMREQUEST, 'POST');

$response = curl_exec($ch);

if (curl_errno($ch)) {
    error_log('createVirtualAcc cURL failed: ' . curl_error($ch));
    return false;
} else {
    
    return ($response);
}

curl_close($ch);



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

            ResponseHelper::send($response['status'], $response['message'], null, $data['status_code']);
        } catch (Exception $e) {
            error_log('Legacy response error: ' . $e->getMessage());
            ResponseHelper::error('An internal server error occurred', 500);
        } catch (PDOException $e) {
            error_log('Legacy database response error: ' . $e->getMessage());
            ResponseHelper::error('An internal server error occurred', 500);
        } catch (Error $e) {
            error_log('Legacy system response error: ' . $e->getMessage());
            ResponseHelper::error('An internal server error occurred', 500);
        }
    }
    

function performPostRequest(string $url, array $data, array $headers = []): string
{
    $curl = curl_init();

    curl_setopt_array($curl, [
        CURLOPT_URL => $url,
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_ENCODING => "",
        CURLOPT_MAXREDIRS => 10,
        CURLOPT_TIMEOUT => 30,
        CURLOPT_HTTP_VERSION => CURL_HTTP_VERSION_1_1,
        CURLOPT_CUSTOMREQUEST => "POST",
        CURLOPT_POSTFIELDS => json_encode($data),
        CURLOPT_HTTPHEADER => $headers,
    ]);

    $response = curl_exec($curl);
    $err = curl_error($curl);

    curl_close($curl);

    if ($err) {
        error_log('performPostRequest cURL failed: ' . $err);
        return false;
    } else {
        return $response;
    }
}




    public function makeGetRequest($url)
    {
        // Initialize a cURL session
        $curl = curl_init();

        curl_setopt_array($curl, array(
            CURLOPT_URL => $url,
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_ENCODING => '',
            CURLOPT_MAXREDIRS => 10,
            CURLOPT_TIMEOUT => 0,
            CURLOPT_FOLLOWLOCATION => true,
            CURLOPT_HTTP_VERSION => CURL_HTTP_VERSION_1_1,
            CURLOPT_CUSTOMREQUEST => 'GET',
        ));

        $response = curl_exec($curl);

        if (curl_errno($curl)) {
            error_log('makeGetRequest cURL failed: ' . curl_error($curl));
            return false;
        }

        // Close the cURL session
        curl_close($curl);

        // Return the response
        return $response;
    }
    public function makeGetRequestJWT($url, $jwt)
    {
       $curl = curl_init();

curl_setopt_array($curl, [
    CURLOPT_URL => $url,
    CURLOPT_RETURNTRANSFER => true,
    CURLOPT_ENCODING => '',
    CURLOPT_MAXREDIRS => 10,
    CURLOPT_TIMEOUT => 0,
    CURLOPT_FOLLOWLOCATION => true,
    CURLOPT_HTTP_VERSION => CURL_HTTP_VERSION_1_1,
    CURLOPT_CUSTOMREQUEST => 'GET',
    CURLOPT_HTTPHEADER => [
        'Authorization: Bearer '.$jwt,
    ],
]);

$response = curl_exec($curl);
curl_close($curl);
        return $response;
    }
  public function bridgecardPin($pin){
      return  \mervick\aesEverywhere\AES256::encrypt($pin, CARDAPIKEY);
    }
    public function makePostRequest($url, $data)
    {
        // Initialize a cURL session
        $ch = curl_init();
        $jsonData = json_encode($data);

        // Set the URL of the API endpoint
        curl_setopt($ch, CURLOPT_URL, $url);

        // Set the request method to POST
        curl_setopt($ch, CURLOPT_CUSTOMREQUEST, "POST");

        // Pass the POST data
        curl_setopt($ch, CURLOPT_POSTFIELDS, ($jsonData));

        // Return the response instead of outputting it directly
        curl_setopt($ch, CURLOPT_RETURNTRANSFER, true);

        // Execute the request and store the response
        $response = curl_exec($ch);

        // Check for errors
        if (curl_errno($ch)) {
            error_log('POST request cURL failed: ' . curl_error($ch));
            return false;
        }

        // Close the cURL session
        curl_close($ch);

        // Return the response
        return $response;
    }
    public function makePostRequest_sh2($url, $data, $headers )
    {
        // Initialize a cURL session
        $curl = curl_init();

// echo 'helli';exit;
        curl_setopt_array($curl, array(
            CURLOPT_URL => $url,
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_ENCODING => '',
            CURLOPT_MAXREDIRS => 10,
            CURLOPT_TIMEOUT => 30,
            CURLOPT_FOLLOWLOCATION => true,
            CURLOPT_HTTP_VERSION => CURL_HTTP_VERSION_1_1,
            CURLOPT_CUSTOMREQUEST => 'POST',
            CURLOPT_POSTFIELDS => $data,
            CURLOPT_HTTPHEADER => $headers
        ));

        $response = curl_exec($curl);

        curl_close($curl);
        // Return the response
        return $response;
    }
    public function makePostRequest_sh($url, $data, $tkn)
    {
        // Initialize a cURL session
        $curl = curl_init();


        curl_setopt_array($curl, array(
            CURLOPT_URL => $url,
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_ENCODING => '',
            CURLOPT_MAXREDIRS => 10,
            CURLOPT_TIMEOUT => 30,
            CURLOPT_FOLLOWLOCATION => true,
            CURLOPT_HTTP_VERSION => CURL_HTTP_VERSION_1_1,
            CURLOPT_CUSTOMREQUEST => 'POST',
            CURLOPT_POSTFIELDS => $data,
            CURLOPT_HTTPHEADER => $tkn
        ));

        $response = curl_exec($curl);

        curl_close($curl);
        // Return the response
        return $response;
    }
    
    
    public function makePostRequest2($url, $data, $tkn)
    {
        // Initialize a cURL session
        $curl = curl_init();


        curl_setopt_array($curl, array(
            CURLOPT_URL => $url,
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_ENCODING => '',
            CURLOPT_MAXREDIRS => 10,
            CURLOPT_TIMEOUT => 0,
            CURLOPT_FOLLOWLOCATION => true,
            CURLOPT_HTTP_VERSION => CURL_HTTP_VERSION_1_1,
            CURLOPT_CUSTOMREQUEST => 'POST',
            CURLOPT_POSTFIELDS => $data,
            CURLOPT_HTTPHEADER => array(
                'Authorization: Bearer ' . $tkn
            ),
        ));

        $response = curl_exec($curl);

        curl_close($curl);
        // Return the response
        return $response;
    }
public function makePostReques992($url, $data, $token)
{
    $curl = curl_init();

    curl_setopt_array($curl, array(
        CURLOPT_URL => $url,
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_POST => true,
        CURLOPT_POSTFIELDS => json_encode($data),
        CURLOPT_HTTPHEADER => array(
            'Content-Type: application/json',
            'Authorization: Bearer ' . $token
        )
    ));

    $response = curl_exec($curl);
    curl_close($curl);
    return $response;
}
public function makePostRequestVT2($url, $data)
{
    $curl = curl_init();

    curl_setopt_array($curl, array(
        CURLOPT_URL => $url,
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_POST => true,
        CURLOPT_POSTFIELDS => json_encode($data),
        CURLOPT_HTTPHEADER => array(
            'api-key: ' . VTSBAK2,
            'secret-key: ' . VTSECRET2,
            'public-key: ' . VT_PK2,
            'Content-Type: application/json',
        )
    ));

    $response = curl_exec($curl);
    curl_close($curl);
    return $response;
}
public function makeGetRequestVT2($url)
{
    // // Append query string if data is provided
    // if (!empty($data) && is_array($data)) {
    //     $query = http_build_query($data);
    //     $url .= (strpos($url, '?') !== false ? '&' : '?') . $query;
    // }

    $curl = curl_init();

    curl_setopt_array($curl, array(
        CURLOPT_URL => $url,
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_HTTPHEADER => array(
            'api-key: ' . VTSBAK2,
            'secret-key: ' . VTSECRET2,
            'public-key: ' . VT_PK2,
            'Content-Type: application/json',
        ),
        CURLOPT_CUSTOMREQUEST => 'GET',
        CURLOPT_TIMEOUT => 30,
    ));

    $response = curl_exec($curl);
    curl_close($curl);

    return $response;
}

public function makePostRequestVT($url, $data)
{
    $curl = curl_init();

    curl_setopt_array($curl, array(
        CURLOPT_URL => $url,
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_POST => true,
        CURLOPT_POSTFIELDS => json_encode($data),
        CURLOPT_HTTPHEADER => array(
            'api-key: ' . VTSBAK,
            'secret-key: ' . VTSECRET,
            'public-key: ' . VT_PK,
            'Content-Type: application/json',
        )
    ));

    $response = curl_exec($curl);
    curl_close($curl);
    return $response;
}

       public function createCard($url, $data) {
           
        //   return json_encode($data);exit;
            // Initialize cURL session
            $ch = curl_init();
    
            // Set cURL options
            curl_setopt($ch, CURLOPT_URL, $url);
            curl_setopt($ch, CURLOPT_RETURNTRANSFER, true);
            curl_setopt($ch, CURLOPT_FOLLOWLOCATION, true);
            curl_setopt($ch, CURLOPT_HTTPHEADER, [
                "token: Bearer ".AUTHTOKEN,
                "Content-Type: application/json"
            ]);
            curl_setopt($ch, CURLOPT_POST, true);
            curl_setopt($ch, CURLOPT_POSTFIELDS, json_encode($data));
    
            // Execute the request
            $response = curl_exec($ch);
    
            // Check for cURL errors
            if (curl_errno($ch)) {
                $errorMessage = curl_error($ch);
                curl_close($ch);
                error_log('Card request cURL failed: ' . $errorMessage);
                return [
                    'status' => false,
                    'message' => "External service request failed"
                ];
            }
    
            // Get HTTP status code
            $httpCode = curl_getinfo($ch, CURLINFO_HTTP_CODE);
    
            // Close cURL session
            curl_close($ch);
    
            // Return response or error based on HTTP status code
            if ($httpCode == 200) {
                return ($response);
            } else {
                return ($response);
            }
        }


public function sendCustomMessage($url, $payload) {
    try {
$curl = curl_init();

curl_setopt_array($curl, array(
  CURLOPT_URL => $url,
  CURLOPT_RETURNTRANSFER => true,
  CURLOPT_ENCODING => '',
  CURLOPT_MAXREDIRS => 10,
  CURLOPT_TIMEOUT => 0,
  CURLOPT_FOLLOWLOCATION => true,
  CURLOPT_HTTP_VERSION => CURL_HTTP_VERSION_1_1,
  CURLOPT_CUSTOMREQUEST => 'POST',
  CURLOPT_POSTFIELDS => $payload,
  CURLOPT_HTTPHEADER => array(
    'Content-Type: application/json'
  ),
));

$response = curl_exec($curl);

curl_close($curl);
return $response;
} catch (Exception $e) {
        error_log('sendCustomMessage failed: ' . $e->getMessage());
        return false;
    }
}


public function sendCustomMessage2($url, $payload) {
    try {
        $authToken = AUTHTOKEN;
        // Initialize cURL session
        $curl = curl_init();

     

        // Set cURL options
        curl_setopt_array($curl, [
            CURLOPT_URL => $url,
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_ENCODING => "",
            CURLOPT_MAXREDIRS => 10,
            CURLOPT_TIMEOUT => 30,
            CURLOPT_HTTP_VERSION => CURL_HTTP_VERSION_1_1,
            CURLOPT_CUSTOMREQUEST => "POST",
            CURLOPT_POSTFIELDS => $payload,
            CURLOPT_HTTPHEADER => [
                "Authorization: " . $authToken,
                "accept: application/json",
                "content-type: application/json"
            ],
        ]);

        // Execute the request and capture the response
        $response = curl_exec($curl);
        
        $err = curl_error($curl);

        // Close the cURL session
        curl_close($curl);

        // Check for errors
        if ($err) {
            error_log('sendCustomMessage2 cURL failed: ' . $err);
            return false;
        }
return $response;
        // Parse and return the response
        return $response;
    } catch (Exception $e) {
        error_log('sendCustomMessage2 failed: ' . $e->getMessage());
        return false;
    }
}


// function sendTwilioMessage($url, $body, $sid, $token) {
//     try {
//         // Create a new Twilio client instance
//         $twilio = new Twilio\Rest\Client($sid, $token);
        
//         // Send the message
//          $message = $twilio->messages->create($url, [
//             "from" => '(229) 441-3190', // Use your Twilio-verified number
//             "body" => $body
//         ]);
        
//         // Return the message SID on success
//         return $message->sid;
//     } catch (Exception $e) {
//         // Handle exceptions
//         return "Error: " . $e->getMessage();
//     }
// }




//         }
        public function createCardHolder($url, $data) {
            // Initialize cURL session
            $ch = curl_init();
    
            // Set cURL options
            curl_setopt($ch, CURLOPT_URL, $url);
            curl_setopt($ch, CURLOPT_RETURNTRANSFER, true);
            curl_setopt($ch, CURLOPT_FOLLOWLOCATION, true);
            curl_setopt($ch, CURLOPT_HTTPHEADER, [
                "token: Bearer ".AUTHTOKEN,
                "Content-Type: application/json"
            ]);
            curl_setopt($ch, CURLOPT_POST, true);
            curl_setopt($ch, CURLOPT_POSTFIELDS, json_encode($data));
    
            // Execute the request
            $response = curl_exec($ch);
    
            // Check for cURL errors
            if (curl_errno($ch)) {
                $errorMessage = curl_error($ch);
                curl_close($ch);
                error_log('Card holder request cURL failed: ' . $errorMessage);
                return [
                    'status' => false,
                    'message' => "External service request failed"
                ];
            }
    
            // Get HTTP status code
            $httpCode = curl_getinfo($ch, CURLINFO_HTTP_CODE);
    
            // Close cURL session
            curl_close($ch);
    
            // Return response or error based on HTTP status code
            if ($httpCode == 200) {
                return ($response);
            } else {
                return ($response);
            }
        }

    public function makePostRequest3($url, $data)
    {
        // Initialize a cURL session
        $curl = curl_init();


        curl_setopt_array($curl, array(
            CURLOPT_URL => $url,
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_ENCODING => '',
            CURLOPT_MAXREDIRS => 10,
            CURLOPT_TIMEOUT => 0,
            CURLOPT_FOLLOWLOCATION => true,
            CURLOPT_HTTP_VERSION => CURL_HTTP_VERSION_1_1,
            CURLOPT_CUSTOMREQUEST => 'POST',
            CURLOPT_POSTFIELDS => json_encode($data),
            CURLOPT_HTTPHEADER => array(
                'Content-Type: application/json'
              ),
        ));

        $response = curl_exec($curl);

        curl_close($curl);
        // Return the response
        return $response;
    }

 public function makePostRequest4($url, $data)
    {
        // Initialize a cURL session
        $curl = curl_init();


        curl_setopt_array($curl, array(
            CURLOPT_URL => $url,
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_ENCODING => '',
            CURLOPT_MAXREDIRS => 10,
            CURLOPT_TIMEOUT => 0,
            CURLOPT_FOLLOWLOCATION => true,
            CURLOPT_HTTP_VERSION => CURL_HTTP_VERSION_1_1,
            CURLOPT_CUSTOMREQUEST => 'POST',
            CURLOPT_POSTFIELDS => json_encode($data),
            CURLOPT_HTTPHEADER => array(
                'x-api-key: '.APIKEY2,
                'Content-Type: application/json'
              ),
        ));

        $response = curl_exec($curl);

        curl_close($curl);
        // Return the response
        return $response;
    }
    public function NPAuth()
    {
        // echo 'hello';exit;
        $data = [
            'email' => NPMAIL,
            'password' => NPPASS
        ];

        $url = NOWPAYMENTS_AUTH_URL;

       $res = $this->makePostRequest3($url, $data);

       return $res;
    }


    public function passresetemailer($data, $sub)
    {
        $currentYear = date('Y');
        $insta = 'https://api.veluxpay.com/public/assets/img/it.png';
        $twitter = 'https://api.veluxpay.com/public/assets/img/tw.png';
        $linkedin = 'https://api.veluxpay.com/public/assets/img/lkn.png';
        // $img = "https://drive.google.com/uc?id=1BIvv3INlHEqs52KCaZQNzweM65t8LKaY";
       $imagePath = 'https://api.paykingweb.com/public/assets/img/attachment/Rectangle%20115.png';
        $template_file = APPROOT . '/controllers/emails/forget_pass_email.php';

        $swap_arr = array(
            "IMGSRC" => $imagePath,
            "USERNAME" => $data['email'],
            "CODE" => $data['otp'],
            
        );

        if (file_exists($template_file)) {
            $message = file_get_contents($template_file);

            foreach ($swap_arr as $key => $value) {
                if (strlen($key) > 2 && trim($key) != "" && !empty($value)) {
                    $message = str_replace("{" . $key . "}", $value, $message);
                } else {
                    error_log("Password reset email placeholder missing: {$key}");
                    ResponseHelper::error('Email template could not be prepared', 500);
                }
            }
        } else {
            error_log("Password reset email template not found: {$template_file}");
            ResponseHelper::error('Email template could not be prepared', 500);
        }

        $data['r_email'] = $data['email'];
        $success = $this->sendHtmlEmailWithAttachment($data['r_email'], $sub, $message);


        // print_r(json_encode($data));
        // exit;


        if ($success) {
            //   $res = [
            //     "status" => "true",
            //     "message" => "Email sent successfully",
            //   ];
            //   echo json_encode($res);
            return true;
        } else {
            return false;
        }
    }
    public function welcome_emailer($data, $sub)
    {
        $currentYear = date('Y');
        $imagePath = 'https://api.paykingweb.com/public/assets/img/attachment/Rectangle%20115.png';
        $template_file = APPROOT . '/controllers/emails/welcome_email.php';

        $swap_arr = array(
            "IMGSRC" => $imagePath,
            "USERNAME" => $data['email'],
            "URL" => $imagePath
        );

        if (file_exists($template_file)) {
            $message = file_get_contents($template_file);

            foreach ($swap_arr as $key => $value) {
                if (strlen($key) > 2 && trim($key) != "" && !empty($value)) {
                    $message = str_replace("{" . $key . "}", $value, $message);
                } else {
                    error_log("Welcome email placeholder missing: {$key}");
                    ResponseHelper::error('Email template could not be prepared', 500);
                }
            }
        } else {
            error_log("Welcome email template not found: {$template_file}");
            ResponseHelper::error('Email template could not be prepared', 500);
        }

        $data['r_email'] = $data['email'];
        $success = $this->sendHtmlEmailWithAttachment($data['email'], $sub, $message);


        // print_r(json_encode($data));
        // exit;


        if ($success) {
            //   $res = [
            //     "status" => "true",
            //     "message" => "Email sent successfully",
            //   ];
            //   echo json_encode($res);
            return true;
        } else {
            return false;
        }
    }
    public function sendOTPEmail($data)
    {
        $currentYear = date('Y');
        // $insta = 'https://api.veluxpay.com/public/assets/img/it.png';
        // $twitter = 'https://api.veluxpay.com/public/assets/img/tw.png';
        // $linkedin = 'https://api.veluxpay.com/public/assets/img/lkn.png';
                $imagePath = 'https://api.paykingweb.com/public/assets/img/attachment/Rectangle%20115.png';
        $template_file = APPROOT . '/controllers/emails/validate_email.php';

        $swap_arr = array(
            "IMGSRC" => $imagePath,
            "USERNAME" => $data['email'],
            "CODE" => $data['otp'],

        );

        if (file_exists($template_file)) {
            $message = file_get_contents($template_file);

            foreach ($swap_arr as $key => $value) {
                if (strlen($key) > 2 && trim($key) != "" && !empty($value)) {
                    $message = str_replace("{" . $key . "}", $value, $message);
                } else {
                    error_log("OTP email placeholder missing: {$key}");
                    ResponseHelper::error('Email template could not be prepared', 500);
                }
            }
        } else {
            error_log("OTP email template not found: {$template_file}");
            ResponseHelper::error('Email template could not be prepared', 500);
        }

        $data['r_email'] = $data['email'];
        $success = $this->sendHtmlEmailWithAttachment($data['email'], 'VALIDATE YOUR EMAIL', $message);


        // print_r(json_encode($data));
        // exit;


        if ($success) {
            //   $res = [
            //     "status" => "true",
            //     "message" => "Email sent successfully",
            //   ];
            //   echo json_encode($res);
            return true;
        } else {
            return false;
        }
    }



    public function detectDevice(string $userAgent, array $serverVars = []): array
    {
        $clientHints = \DeviceDetector\ClientHints::factory($serverVars);
        $detector = new \DeviceDetector\DeviceDetector($userAgent, $clientHints);
        $detector->parse();

        $result = [
            'user_agent' => $userAgent,
            'bot' => null,
            'os' => [],
            'client' => [],
            'device' => [
                'type' => '',
                'brand' => '',
                'model' => '',
            ],
            'os_family' => 'Unknown',
            'browser_family' => 'Unknown',
        ];

        if ($detector->isBot()) {
            $result['bot'] = $detector->getBot();
            return $result;
        }

        $result['os'] = $detector->getOs() ?? [];
        $result['os_family'] = $result['os']['family'] ?? 'Unknown';
        unset($result['os']['short_name'], $result['os']['family']);

        $result['client'] = $detector->getClient() ?? [];
        if ($detector->isBrowser() && isset($result['client']['family'])) {
            $result['browser_family'] = $result['client']['family'];
        }
        unset($result['client']['short_name'], $result['client']['family']);

        $result['device'] = [
            'type' => $detector->getDeviceName(),
            'brand' => $detector->getBrandName(),
            'model' => $detector->getModel(),
        ];

        return $result;
    }
    // public function getDeviceInfo(): array {
    //     return [
    //         'model' => $this->clientHints->getModel(),
    //         'platform' => $this->clientHints->getOperatingSystem(),
    //         'platformVersion' => $this->clientHints->getOperatingSystemVersion(),
    //         'architecture' => $this->clientHints->getArchitecture(),
    //         'bitness' => $this->clientHints->getBitness(),
    //         'app' => $this->clientHints->getApp(),
    //         'isMobile' => $this->clientHints->isMobile(),
    //         'formFactors' => $this->clientHints->getFormFactors(),
    //     ];
    // }

    /**
     * Generate a hash based on device details
     * 
     * @return string
     */
    // public function generateDeviceHash(): string {
    //     $deviceInfo = $this->getDeviceInfo();

    //     // Create a unique string using the device details
    //     $uniqueString = implode('|', $deviceInfo);

    //     // Generate a hash from the unique string
    //     return hash('sha256', $uniqueString);
    // }

    // /**
    //  * Compare current device hash with the stored one
    //  * 
    //  * @param string $existingHash
    //  * @return bool
    //  */
    // public function compareDeviceHash(string $existingHash): bool {
    //     $currentHash = $this->generateDeviceHash();

    //     return $currentHash === $existingHash;
    // }

    public function generateSixDigitValue()
    {
        $random = mt_rand(0, 9999999999); // Generate a random number between 0 and 999
        $timeString = date('s'); // Get current seconds (or you can use 'u' for microseconds)

        // Concatenate and then take the last 6 digits to ensure it's always 6 digits
        $combined = $random . $timeString;
        return substr(str_pad($combined, 6, '0', STR_PAD_LEFT), -6);
    }
    public function generateNineDigitValue()
    {
        $random = mt_rand(0, 99999999); // Generate a random number between 0 and 999
        $timeString = date('s'); // Get current seconds (or you can use 'u' for microseconds)

        // Concatenate and then take the last 6 digits to ensure it's always 6 digits
        $combined = $random . $timeString;
        return substr(str_pad($combined, 9, '0', STR_PAD_LEFT), -9);
    }
    public function generateElevenDigitValue()
    {
        $random = mt_rand(0, 99999999999); // Generate a random number between 0 and 999
        $timeString = date('s'); // Get current seconds (or you can use 'u' for microseconds)

        // Concatenate and then take the last 6 digits to ensure it's always 6 digits
        $combined = $random . $timeString;
        return substr(str_pad($combined, 11, '0', STR_PAD_LEFT), -11);
    }
    public function generateRequestId() {
    // Set timezone to Africa/Lagos (GMT+1)
    date_default_timezone_set('Africa/Lagos');

    // Get current date and time in the format YYYYMMDDHHII
    $datetime = date('YmdHi');

    // Generate a random alphanumeric string (optional length: 10)
    $randomStr = bin2hex(random_bytes(5)); // gives 10 hex characters

    // Concatenate and return request_id
    return $datetime . $randomStr;
}



    // public function testemail()
    // {


    //     $mail = new PHPMailer(true);

    //     try {
    //         // Server settings
    //         $mail->isSMTP();                                      // Set mailer to use SMTP
    //         $mail->Host = 'smtp.titan.email';         // Specify main SMTP server (replace with your mail provider's SMTP server)
    //         $mail->SMTPAuth = true;                               // Enable SMTP authentication
    //         $mail->Username = 'info@paykingweb.com';           // Your SMTP email (replace with your email)
    //         $mail->Password = 'Passw0rd4###';              // Your SMTP email password
    //         $mail->SMTPSecure = 'TLS'; // Enable TLS encryption; use 'ssl' if your provider requires it
    //         $mail->Port = 587;                                    // TCP port to connect to (replace with your provider's port, usually 587 for TLS)

    //         // Recipients
    //         $mail->setFrom('info@paykingweb.com', 'PAYKING');
    //         $mail->addAddress('brainiacog833@gmail.com', 'me');  // Add a recipient

    //         // Content
    //         $mail->isHTML(true);                                  // Set email format to HTML
    //         $mail->Subject = 'Here is the subject';
    //         $mail->Body    = 'This is the HTML message body <b>in bold!</b>';
    //         $mail->AltBody = 'This is the body in plain text for non-HTML mail clients';

    //         $mail->send();
    //         echo 'Message has been sent';
    //     } catch (Exception $e) {
    //         echo "Message could not be sent. Mailer Error: {$mail->ErrorInfo}";
    //     }
    // }

    public function sendHtmlEmailWithAttachment($to, $subject, $message)
    {
        $mail = new PHPMailer;

        try {
            $mail->isSMTP();                                      // Set mailer to use SMTP
            $mail->Host = MAIL_HOST;         // Specify main SMTP server
            $mail->SMTPAuth = true;                               // Enable SMTP authentication
            $mail->Username = MAIL_USERNAME;
            $mail->Password = MAIL_PASSWORD;
            $mail->SMTPSecure = MAIL_PORT == 465 ? 'ssl' : 'TLS'; // Enable TLS/SSL encryption
            $mail->Port = MAIL_PORT;                                    // TCP port to connect to (replace with your provider's port, usually 587 for TLS)
            $mail->Timeout = 3; // Set connection timeout to 3 seconds

            // Recipients
            $mail->setFrom(MAIL_FROM_EMAIL ?: MAIL_USERNAME, MAIL_FROM_NAME);
            $mail->addAddress($to, 'me');     // Add a recipient


            $mail->isHTML(true);                                  // Set email format to HTML

            $mail->Subject = $subject;
            $mail->Body    = $message;
            // $mail->AltBody = 'This is the body in plain text for non-HTML mail clients';

            if ($mail->send()) {

                return true;
            } else {
                error_log('Mailer Error: ' . $mail->ErrorInfo);
                return false;
            }
        } catch (Exception $e) {
            error_log('Mailer exception: ' . $e->getMessage());
            return false;
        }
    }
    public function handleResponseWithData($data)
    {
        try {
            // Ensure that 'status' and 'message' keys exist in the data array
            if (!isset($data['status']) || !isset($data['status']) || !isset($data['message']) || !isset($data['data'])) {
                throw new Exception("Invalid input data. 'status' and 'message' keys are required.");
            }

            if (isset($data['access_token'])) {
                $response = [
                    'status' => $data['status'],
                    'message' => $data['message'],
                    'access_token' => $data['access_token'],
                    'data' => $data['data'],
                ];
                ResponseHelper::send($data['status'], $data['message'], $data['data'], $data['status_code'], ['access_token' => $data['access_token']]);
            }

            // Prepare the response
            $response = [
                'status' => $data['status'],
                'message' => $data['message'],
                'data' => $data['data'],
            ];

            ResponseHelper::send($response['status'], $response['message'], $response['data'], $data['status_code']);
        } catch (Exception $e) {
            error_log('Legacy response with data error: ' . $e->getMessage());
            ResponseHelper::error('An internal server error occurred', 500);
        } catch (PDOException $e) {
            error_log('Legacy database response with data error: ' . $e->getMessage());
            ResponseHelper::error('An internal server error occurred', 500);
        } catch (Error $e) {
            error_log('Legacy system response with data error: ' . $e->getMessage());
            ResponseHelper::error('An internal server error occurred', 500);
        }
    }


    public function generateUniqueId()
    {
        // Generate a UUID
        $uuid = uniqid('', true);

        // Get the current timestamp
        $timestamp = microtime(true);

        // Hash them together to ensure uniqueness
        $uniqueId = hash('sha256', $uuid . $timestamp);

        return $uniqueId;
    }

    public function updateValidationlog($data)
    {

        $this->userModel->updateValidationlog($data);
    }


    public function getData()
    {
        $raw = file_get_contents('php://input');
        $data = json_decode($raw, true);
        //print_r($raw);

        if (json_encode($data) === 'null') {
            return $data =  $_POST;
        } else {
            return $data;
        }
        exit;
    }

    public function getMyJsonID($token, $serverKey)
    {

        return    $JWT_token = JWT::encode($token, $serverKey);
    }



    public function getAuthorizationHeader()
    {
        $headers =  null;
        if (isset($_SERVER['Authorization'])) {

            $headers = trim($_SERVER['Authorization']);
        } else if (isset($_SERVER['HTTP_AUTHORIZATION'])) {
            $headers = trim($_SERVER['HTTP_AUTHORIZATION']);
        } elseif (function_exists('apache_request_headers')) {
            $requestHeaders = apache_request_headers();
            foreach ($requestHeaders as $name => $value) {
                if (strtolower($name) === 'authorization') {
                    $headers = trim($value);
                    break;
                }
            }
        }


        return $headers;
    }

    public function bearer()
    {


        $this->auth_header  = $this->getAuthorizationHeader();


        if (
            $this->auth_header
            &&
            preg_match('#Bearer\s(\S+)#', $this->auth_header, $matches)
        ) {

            return $bearer = $matches['1'];
        }
    }




    public function myJsonID($bearer, $serverKey)
    {
        $myJsonID = JWT::decode($bearer, $serverKey);
        if ($myJsonID === 401) {
            return false;
        } else {

            return $myJsonID;
        }
    }



    public function serverKey()
    {
        return   'secret_server_keysa' . date("M");
    }



    //JWT::decode($bearer,'secret_server_key'.date("H"))
    public function RouteProtecion(bool $allowExpiredSubscription = false)
    {
        $userData = $this->getAuthenticatedUser();
        if (!$allowExpiredSubscription) {
            $this->requireActiveSubscription();
        }
        return $userData;
    }

    protected function getAuthSessionModel()
    {
        if ($this->authSessionModel === null) {
            require_once APPROOT . '/models/AuthSession.php';
            $this->authSessionModel = new AuthSession();
        }
        return $this->authSessionModel;
    }

    protected function getRolePermissionService()
    {
        require_once APPROOT . '/services/RolePermissionService.php';
        return new RolePermissionService();
    }

    protected function createSessionToken(string $scope, array $identity, int $ttl, ?int $activeRoleAssignmentId = null): string
    {
        if (!in_array($scope, ['tenant', 'platform'], true)) {
            throw new InvalidArgumentException('Invalid authentication scope');
        }

        $now = time();
        $sessionId = bin2hex(random_bytes(24));
        $jti = bin2hex(random_bytes(32));
        $expiresAt = $now + $ttl;
        $claims = array_merge($identity, [
            'type' => $scope,
            'aud' => 'gatherly:' . $scope,
            'iss' => rtrim((string) URLROOT, '/'),
            'sid' => $sessionId,
            'jti' => $jti,
            'iat' => $now,
            'exp' => $expiresAt,
        ]);
        $session = [
            'session_id' => $sessionId,
            'auth_scope' => $scope,
            'tenant_id' => $scope === 'tenant' ? $identity['tenant_id'] : null,
            'user_id' => $scope === 'tenant' ? $identity['user_id'] : null,
            'platform_user_id' => $scope === 'platform' ? $identity['platform_user_id'] : null,
            'active_role_assignment_id' => $scope === 'tenant' ? $activeRoleAssignmentId : null,
            'jti_hash' => hash('sha256', $jti),
            'expires_at' => $expiresAt,
        ];

        if (!$this->getAuthSessionModel()->create($session)) {
            throw new RuntimeException('Unable to create authentication session');
        }

        return JWT::encode($claims, $this->serverKey, 'HS256');
    }

    protected function revokeAuthenticatedSession(string $scope, $claims, array $identity): bool
    {
        if (
            !is_object($claims)
            || empty($claims->sid)
            || empty($claims->jti)
            || !is_string($claims->sid)
            || !is_string($claims->jti)
        ) {
            return false;
        }

        return $this->getAuthSessionModel()->revoke(
            $scope,
            $claims->sid,
            hash('sha256', $claims->jti),
            $identity
        );
    }

    public function getAuthenticatedUser()
    {
        if ($this->authenticatedContext !== null) {
            return $this->authenticatedContext['user'];
        }

        $token = $this->bearer();
        if (!$token) {
            ResponseHelper::error('Authorization header missing', 401);
        }

        try {
            $claims = $this->myJsonID($token, $this->serverKey);
            if (!$claims || !is_object($claims)) {
                throw new UnexpectedValueException('Invalid token');
            }

            if (
                !isset($claims->iss)
                || !is_string($claims->iss)
                || !hash_equals(rtrim((string) URLROOT, '/'), $claims->iss)
            ) {
                throw new UnexpectedValueException('Invalid token issuer');
            }

            // Platform tokens are strictly forbidden on tenant-scoped customer endpoints
            if (
                !isset($claims->aud, $claims->type)
                || $claims->aud !== 'gatherly:tenant'
                || $claims->type !== 'tenant'
            ) {
                throw new UnexpectedValueException('Platform tokens cannot be used on tenant-scoped endpoints');
            }

            foreach (['user_id', 'tenant_id', 'iat', 'exp', 'sid', 'jti'] as $claim) {
                if (!isset($claims->{$claim}) || $claims->{$claim} === '') {
                    throw new UnexpectedValueException('Required token claim missing');
                }
            }
            if (!is_numeric($claims->iat) || !is_numeric($claims->exp) || (int)$claims->exp <= time()) {
                throw new UnexpectedValueException('Token expired or has invalid timestamps');
            }
            if ((int)$claims->iat > time() + 60) {
                throw new UnexpectedValueException('Token issued in the future');
            }

            $user = $this->userModel->getAuthenticatedUser($claims->user_id, $claims->tenant_id);
            if (
                !$user
                || Authorization::isPlatformRole($user->role)
            ) {
                throw new UnexpectedValueException('Authenticated identity could not be resolved');
            }

            $tenant = $this->userModel->getTenantByPublicId($claims->tenant_id);
            if (!$tenant || (isset($tenant->status) && $tenant->status === 'suspended')) {
                throw new UnexpectedValueException('Authenticated tenant could not be resolved');
            }

            $activeSession = $this->getAuthSessionModel()->findActive(
                'tenant',
                (string) $claims->sid,
                hash('sha256', (string) $claims->jti),
                ['user_id' => (string) $user->user_id, 'tenant_id' => (string) $tenant->tenant_id]
            );
            if (!$activeSession) {
                throw new UnexpectedValueException('Authentication session is no longer active');
            }

            $roleService = $this->getRolePermissionService();
            $activeAssignment = !empty($activeSession->active_role_assignment_id)
                ? $roleService->getAssignment(
                    (string) $tenant->tenant_id,
                    (string) $user->user_id,
                    (int) $activeSession->active_role_assignment_id
                )
                : null;
            if (!$activeAssignment) {
                throw new UnexpectedValueException('No active role assignment is attached to this session');
            }

            $this->authenticatedContext = [
                'user' => $user,
                'tenant' => $tenant,
                'user_id' => (string) $user->user_id,
                'tenant_id' => (string) $tenant->tenant_id,
                'role' => $activeAssignment->role_key,
                'assignment' => $activeAssignment,
                'permissions' => $activeAssignment->permissions,
                'claims' => $claims,
                'accessible_branches' => null
            ];
            return $user;
        } catch (Throwable $e) {
            error_log('Authentication failed: ' . $e->getMessage());
            ResponseHelper::error('Invalid or expired token', 401);
        }
    }

    public function getAuthenticatedTenant()
    {
        $this->getAuthenticatedUser();
        return $this->authenticatedContext['tenant'];
    }

    public function getAuthenticatedRole()
    {
        $this->getAuthenticatedUser();
        return $this->authenticatedContext['role'];
    }

    public function getAuthenticatedContext()
    {
        $this->getAuthenticatedUser();
        return $this->authenticatedContext;
    }

    public function getAccessibleBranches()
    {
        $context = $this->getAuthenticatedContext();
        if ($context['accessible_branches'] === null) {
            $context['accessible_branches'] = $this->getRolePermissionService()->getAccessibleBranchesForAssignment(
                $context['assignment'],
                $context['tenant_id']
            );
            $this->authenticatedContext = $context;
        }
        return $this->authenticatedContext['accessible_branches'];
    }

    public function requireBranchAccess($branchId)
    {
        $context = $this->getAuthenticatedContext();
        if (!is_string($branchId) || trim($branchId) === '' || !$this->getRolePermissionService()->canAccessBranch(
            $context['assignment'],
            trim($branchId)
        ) || !$this->userModel->getBranchById(trim($branchId), $context['tenant_id'])) {
            ResponseHelper::error('Branch not found or access denied', 404);
        }

        return $this->userModel->getBranchById(trim($branchId), $context['tenant_id']);
    }

    public function getRequestedBranchId()
    {
        $headerBranchId = $_SERVER['HTTP_X_BRANCH_ID'] ?? null;
        $queryBranchId = $_GET['branch_id'] ?? null;
        $branchId = $headerBranchId ?: $queryBranchId;
        return $branchId !== null ? trim((string) $branchId) : null;
    }

    public function getEffectiveBranchContext($requireBranchForBranchAdmins = false)
    {
        $userData = $this->getAuthenticatedUser();
        $userId = $userData->user_id ?? $userData->id;
        $tenantId = $userData->tenant_id;
        $role = $userData->role;

        $branchId = $this->getRequestedBranchId();

        if (!empty($branchId)) {
            $context = $this->getAuthenticatedContext();
            if (!$this->getRolePermissionService()->canAccessBranch($context['assignment'], $branchId)) {
                ResponseHelper::error('Branch not found or access denied', 403);
            }
            return $this->userModel->getBranchById($branchId, $tenantId);
        }

        // No branch specified in request
        $context = $this->getAuthenticatedContext();
        if (($context['assignment']->scope_type ?? null) !== 'tenant') {
            $accessible = $this->getAccessibleBranches();
            if (empty($accessible)) {
                ResponseHelper::error('No authorized branch assigned to this account', 403);
            }
            if ($requireBranchForBranchAdmins) {
                $first = $accessible[0];
                $bId = is_object($first) ? ($first->branch_id ?? $first->id) : ($first['branch_id'] ?? $first['id']);
                return $this->userModel->getBranchById($bId, $tenantId);
            } else {
                ResponseHelper::error('Organization-wide access denied for branch-scoped user', 403);
            }
        }

        return null;
    }

    public function getAuthenticatedBranch($required = false)
    {
        $userData = $this->getAuthenticatedUser();
        $branchId = $this->getRequestedBranchId();
        if ($branchId === null || $branchId === '') {
            if ($required) {
                ResponseHelper::error('Branch context is required', 422);
            }
            return null;
        }

        $context = $this->getAuthenticatedContext();
        if (!$this->getRolePermissionService()->canAccessBranch($context['assignment'], $branchId)) {
            ResponseHelper::error('Branch not found or access denied', 403);
        }

        return $this->userModel->getBranchById($branchId, $userData->tenant_id);
    }

    public function authorize(array $allowedRoles)
    {
        $this->getAuthenticatedUser();
        if (!in_array($this->authenticatedContext['role'], $allowedRoles, true)) {
            ResponseHelper::error('Unauthorized', 403);
        }
        return true;
    }

    public function authorizeAction($action)
    {
        $context = $this->getAuthenticatedContext();
        if (!$this->getRolePermissionService()->hasPermission($context['assignment'] ?? null, (string) $action)) {
            ResponseHelper::error('Unauthorized', 403);
        }

        // Expired tenants retain access to billing status/history and checkout only.
        // Every other tenant-authorized action is blocked centrally, so CRUD cannot
        // bypass subscription enforcement merely because a controller omitted a
        // feature-specific requireActiveSubscription() call.
        $billingRecoveryActions = ['billing.view', 'billing.manage'];
        if (!in_array((string) $action, $billingRecoveryActions, true) && !$this->subscriptionAccessChecked) {
            $this->requireActiveSubscription();
        }

        return true;
    }

    protected function requireFinanceBranchScope($branchId, $requireAccountBranch = false)
    {
        if ($branchId === null || trim((string) $branchId) === '') {
            return;
        }

        $context = $this->getAuthenticatedContext();
        $branch = $this->userModel->getBranchById(
            trim((string) $branchId),
            $context['tenant_id']
        );
        if (
            !$branch
            || !$this->getRolePermissionService()->canAccessBranch(
                $context['assignment'],
                (string) $branch->branch_id
            )
        ) {
            ResponseHelper::error('Branch not found or access denied', 403);
        }

        if (!$this->userModel->supportsBranchScopedFinanceData((bool) $requireAccountBranch)) {
            ResponseHelper::error('Branch-scoped financial data is unavailable until the database supports branch ownership', 501);
        }
    }

    /**
     * Enforce active subscription and plan entitlement access control.
     * Denies expired organizations with HTTP 402 Payment Required and provides recovery billing URL.
     * Platform administrator credentials are explicitly exempt.
     *
     * @param string|null $requiredFeature Optional feature key (e.g. 'members.create', 'branches.create', 'email.automated', 'email.bulk')
     * @param int|null $usageCount Optional units requested
     * @return array Subscription and entitlement details
     */
    public function requireActiveSubscription(?string $requiredFeature = null, ?int $usageCount = null): array
    {
        // 1. Platform administrator credentials bypass organization subscription enforcement
        $token = $this->bearer();
        if ($token) {
            $claims = $this->myJsonID($token, $this->serverKey);
            if ($claims && (
                (isset($claims->aud) && $claims->aud === 'gatherly:platform') ||
                (isset($claims->type) && $claims->type === 'platform')
            )) {
                $this->subscriptionAccessChecked = true;
                return ['status' => 'exempt', 'is_platform' => true];
            }
        }

        $tenant = $this->getAuthenticatedTenant();
        $tenantId = (string)($tenant->tenant_id ?? '');
        if ($tenantId === '') {
            ResponseHelper::error('Organization context could not be resolved', 403);
        }

        require_once APPROOT . '/services/BillingService.php';
        require_once APPROOT . '/services/EntitlementService.php';

        $billingService = new BillingService($this->userModel->db ?? null, $this->userModel);
        $subStatus = $billingService->getSubscriptionStatus($tenantId);

        $effectiveStatus = strtolower(trim((string)($subStatus['status'] ?? 'trial')));

        // If covered by centralized network parent, access is active
        $isNetworkCovered = !empty($subStatus['network_coverage']['is_covered_by_parent']);
        if ($isNetworkCovered) {
            $effectiveStatus = 'active';
        }

        if (in_array($effectiveStatus, ['expired', 'past_due', 'unpaid', 'cancelled', 'canceled'], true)) {
            ResponseHelper::send(false, 'Your Gatherly subscription has expired. Please renew your subscription to continue accessing organization features.', [
                'error_code' => 'SUBSCRIPTION_EXPIRED',
                'subscription_status' => $effectiveStatus,
                'plan_key' => $subStatus['plan_key'] ?? 'starter',
                'renewal_url' => '/dashboard/billing',
                'feature' => $requiredFeature
            ], 402);
        }

        // 2. Feature and quota entitlement checks
        $entitlementService = new EntitlementService($this->userModel->db ?? null, $billingService);
        if ($requiredFeature !== null) {
            try {
                if ($requiredFeature === 'members.create' || $requiredFeature === 'members.limit') {
                    $entitlementService->assertCanAddMember($tenantId);
                } elseif ($requiredFeature === 'branches.create' || $requiredFeature === 'branches.limit') {
                    $entitlementService->assertCanCreateBranch($tenantId);
                } elseif ($requiredFeature === 'email.automated') {
                    $entitlementService->assertCanSendAutomatedEmail($tenantId, $usageCount ?: 1);
                } elseif ($requiredFeature === 'email.bulk') {
                    $entitlementService->assertCanSendBulkEmail($tenantId);
                }
            } catch (Exception $e) {
                $code = $e->getCode() === 402 ? 402 : 403;
                $errCode = $code === 402 ? 'SUBSCRIPTION_EXPIRED' : 'ENTITLEMENT_LIMIT_EXCEEDED';
                ResponseHelper::send(false, $e->getMessage(), [
                    'error_code' => $errCode,
                    'feature' => $requiredFeature,
                    'upgrade_url' => '/dashboard/billing'
                ], $code);
            }
        }

        $this->subscriptionAccessChecked = true;
        return $subStatus;
    }


    public function getPlatformUserModel()
    {
        if ($this->platformUserModel === null) {
            require_once APPROOT . '/models/PlatformUser.php';
            $this->platformUserModel = new PlatformUser($this->userModel->db ?? null);
        }
        return $this->platformUserModel;
    }

    public function getAuditService()
    {
        if ($this->auditService === null) {
            require_once APPROOT . '/services/AuditService.php';
            $this->auditService = new AuditService($this->userModel->db ?? null);
        }
        return $this->auditService;
    }

    public function getAuthenticatedPlatformUser()
    {
        if ($this->authenticatedPlatformContext !== null) {
            return $this->authenticatedPlatformContext['user'];
        }

        $token = $this->bearer();
        if (!$token) {
            ResponseHelper::error('Authorization header missing', 401);
        }

        try {
            $claims = $this->myJsonID($token, $this->serverKey);
            if (!$claims || !is_object($claims)) {
                throw new UnexpectedValueException('Invalid token format');
            }

            if (
                !isset($claims->iss)
                || !is_string($claims->iss)
                || !hash_equals(rtrim((string) URLROOT, '/'), $claims->iss)
            ) {
                throw new UnexpectedValueException('Invalid token issuer');
            }

            // Strict audience and type verification
            if (!isset($claims->aud) || $claims->aud !== 'gatherly:platform') {
                throw new UnexpectedValueException('Invalid token audience: platform credential required');
            }
            if (!isset($claims->type) || $claims->type !== 'platform') {
                throw new UnexpectedValueException('Invalid token type: platform credential required');
            }

            // Explicitly reject customer tenant tokens
            if (!empty($claims->tenant_id)) {
                throw new UnexpectedValueException('Customer tenant credentials cannot access platform administration');
            }

            if (
                !isset($claims->platform_user_id, $claims->sid, $claims->jti)
                || trim((string)$claims->platform_user_id) === ''
                || trim((string)$claims->sid) === ''
                || trim((string)$claims->jti) === ''
            ) {
                throw new UnexpectedValueException('Platform user identifier claim missing');
            }

            if (!is_numeric($claims->iat) || !is_numeric($claims->exp) || (int)$claims->exp <= time()) {
                throw new UnexpectedValueException('Token expired or has invalid timestamps');
            }
            if ((int)$claims->iat > time() + 60) {
                throw new UnexpectedValueException('Token issued in the future');
            }

            $platformUserId = trim((string)$claims->platform_user_id);
            $model = $this->getPlatformUserModel();
            $platformUser = $model->getPlatformUserById($platformUserId);

            if (!$platformUser) {
                throw new UnexpectedValueException('Platform user account not found');
            }
            if ($platformUser->status !== 'active') {
                throw new UnexpectedValueException('Platform user account is suspended or inactive');
            }
            if ((string)$platformUser->role !== (string)$claims->role || !Authorization::isPlatformRole($platformUser->role)) {
                throw new UnexpectedValueException('Platform role mismatch or invalid role');
            }

            if (!$this->getAuthSessionModel()->findActive(
                'platform',
                (string) $claims->sid,
                hash('sha256', (string) $claims->jti),
                ['platform_user_id' => $platformUserId]
            )) {
                throw new UnexpectedValueException('Authentication session is no longer active');
            }

            $permissions = $model->getUserPermissions($platformUserId);
            $platformUser->permissions = $permissions;

            $this->authenticatedPlatformContext = [
                'user' => $platformUser,
                'claims' => $claims,
                'permissions' => $permissions,
            ];

            return $platformUser;
        } catch (Throwable $e) {
            error_log('Platform authentication failed: ' . $e->getMessage());
            ResponseHelper::error('Invalid or expired platform token', 401);
        }
    }

    public function requirePlatformAdmin()
    {
        return $this->getAuthenticatedPlatformUser();
    }

    public function getAuthenticatedPlatformContext()
    {
        $this->getAuthenticatedPlatformUser();
        return $this->authenticatedPlatformContext;
    }

    public function requirePlatformPermission($permission)
    {
        $platformUser = $this->getAuthenticatedPlatformUser();
        $granted = $platformUser->permissions ?? [];

        if (!Authorization::platformCan($platformUser->role, $permission, $granted)) {
            $audit = $this->getAuditService();
            try {
                $audit->logEvent(
                    $platformUser->platform_user_id,
                    $platformUser->role,
                    $permission,
                    'platform',
                    null,
                    null,
                    'denied',
                    ['reason' => 'insufficient_platform_permissions', 'requested_permission' => $permission]
                );
            } catch (Throwable $e) {
                error_log('Audit logging denied access failed: ' . $e->getMessage());
            }

            ResponseHelper::error('Access denied: missing required platform permission ' . $permission, 403);
        }

        return $platformUser;
    }

    //echo $bearer;
    public function getuserbyid()
    {
        $bearer = $this->bearer();

        if ($bearer) {
            $userId = $this->myJsonID($bearer, $this->serverKey);

            if (!isset($userId)) {
                ResponseHelper::error('Oops Something Went Wrong x get!!', 200, ['status' => 'false']);
            }
            $vb = $this->userModel->getuserbyid($userId->user_id);

            if (empty($userId->user_id)) {
                ResponseHelper::error('User not found', 401);
            } else {

                return $vb;
            }
        }
    }

    public function getSafeHavenCredentials()
    {
        try {
            $userData = $this->RouteProtecion();
        } catch (UnexpectedValueException $e) {
            error_log('SafeHaven auth failure: ' . $e->getMessage());
            ResponseHelper::error('Invalid token', 401);
        }
        
        $assertion = $this->generateClientAssertion();
        $ass = json_decode($assertion);
        if(!$ass->client_assertion){
             ResponseHelper::error('Invalid token internal.', 200, ['status' => false]);
        }
            $token = $ass->client_assertion;
        
        // echo $assertion; exit;

        // SafeHaven OAuth URL
        $url = SAFEHAVEN_URL_OAUTH;

        // Request payload
        $data = json_encode([
            'grant_type' => 'client_credentials',
            'client_assertion_type' => 'urn:ietf:params:oauth:client-assertion-type:jwt-bearer',
            'client_assertion' => $token,
            'client_id' => FMBCLIENTID
        ]);
        // echo ($data); exit;

        // Headers
        $headers = [
            "accept: application/json",
            "content-type: application/json"
        ];

        // Use your existing helper to send the POST request
        $response = $this->makePostRequest_sh($url, $data, $headers);

        // Return the API response as JSON
        return json_decode($response);
    }
}
