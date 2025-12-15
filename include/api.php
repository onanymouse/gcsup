<?php
// C:\xampp\htdocs\genieacs\include\api.php
// Matikan semua output error PHP agar tidak merusak format JSON
error_reporting(0);
header('Content-Type: application/json');

// 1. Load Konfigurasi
if (!file_exists('config.php')) {
    die(json_encode(['status'=>'error', 'message'=>'Config not found']));
}
define('GENIE_ACCESS', true);
require_once 'config.php';

$action = $_GET['action'] ?? '';
$method = $_SERVER['REQUEST_METHOD'];

// --- DATABASE JSON LOKAL (Tags) ---
$jsonFile = __DIR__ . '/../data/tags.json';

// Fungsi Baca Tag Lokal
function getLocalTags() {
    global $jsonFile;
    if (!file_exists($jsonFile)) return [];
    $content = file_get_contents($jsonFile);
    return json_decode($content, true) ?? [];
}

// Fungsi Simpan Tag Lokal
function saveLocalTag($id, $tag) {
    global $jsonFile;
    $data = getLocalTags();
    
    // Jika tag kosong, hapus dari database. Jika ada, simpan/update.
    if (trim($tag) === '') {
        if (isset($data[$id])) unset($data[$id]);
    } else {
        $data[$id] = $tag;
    }
    
    // Buat folder data jika belum ada
    $dir = dirname($jsonFile);
    if (!is_dir($dir)) mkdir($dir, 0777, true);
    
    file_put_contents($jsonFile, json_encode($data, JSON_PRETTY_PRINT));
}

// --- HELPER: Fungsi Komunikasi ke GenieACS ---
function callGenie($endpoint, $method = 'GET', $data = null) {
    $ch = curl_init(GENIE_URL . $endpoint);
    curl_setopt($ch, CURLOPT_RETURNTRANSFER, true);
    curl_setopt($ch, CURLOPT_TIMEOUT, GENIE_TIMEOUT);
    curl_setopt($ch, CURLOPT_USERPWD, GENIE_USER . ':' . GENIE_PASS);
    
    // Bypass SSL (Penting untuk localhost/IP)
    curl_setopt($ch, CURLOPT_SSL_VERIFYPEER, false);
    curl_setopt($ch, CURLOPT_SSL_VERIFYHOST, false);

    if ($method !== 'GET') {
        if ($method === 'POST') curl_setopt($ch, CURLOPT_POST, true);
        else curl_setopt($ch, CURLOPT_CUSTOMREQUEST, $method);
        
        if ($data !== null) {
            curl_setopt($ch, CURLOPT_POSTFIELDS, json_encode($data));
            curl_setopt($ch, CURLOPT_HTTPHEADER, ['Content-Type: application/json']);
        }
    }

    $response = curl_exec($ch);
    $httpCode = curl_getinfo($ch, CURLINFO_HTTP_CODE);
    $err = curl_error($ch);
    curl_close($ch);

    if ($err) return ['error' => $err];
    
    // Cek HTTP Code (Jika bukan 200 OK, berarti error dari GenieACS)
    if ($httpCode >= 400) {
        return ['error' => "GenieACS Error ($httpCode)", 'details' => strip_tags($response)];
    }
    
    $decoded = json_decode($response, true);
    // Jika gagal decode JSON (misal server error HTML), kembalikan error
    if (json_last_error() !== JSON_ERROR_NONE) {
        return ['error' => 'Invalid JSON from GenieACS', 'raw_response' => substr($response, 0, 200)];
    }
    return $decoded;
}

// --- 1. ACTION: SEARCH (Pencarian Device) ---
if ($action === 'search') {
    $k = $_GET['keyword'] ?? '';
    $limit = isset($_GET['limit']) ? intval($_GET['limit']) : 50;
    $query = new stdClass();
    
    if ($k) {
        // Cari berdasarkan ID, User, IP, atau SSID (Case Insensitive)
        $regex = ['$regex' => $k, '$options' => 'i'];
        $query = ['$or' => [
            ['_id' => $regex],
            ['_tags' => $regex],
            ['VirtualParameters.pppoeUsername' => $regex],
            ['VirtualParameters.SSID' => $regex],
            ['VirtualParameters.pppoeIP' => $regex],
            ['_ip' => $regex]
        ]];
    }
    
    // Ambil field seperlunya agar ringan
    $projection = implode(',', [
        '_id', '_tags', '_lastInform', '_ip',
        'VirtualParameters', 
        'InternetGatewayDevice.WANDevice', 
        'InternetGatewayDevice.LANDevice',
        'Device.WANDevice', 
        'Device.LANDevice'
    ]);

    // Ubah format sort menjadi JSON Object agar diterima oleh GenieACS
    $sort = json_encode(['_lastInform' => -1]);
    // Tambahkan urlencode pada projection agar lebih aman
    $endpoint = "/devices/?query=" . urlencode(json_encode($query)) . "&projection=" . urlencode($projection) . "&sort=" . urlencode($sort) . "&limit=" . $limit;
    
    $res = callGenie($endpoint);
    
    // GABUNGKAN DENGAN TAG LOKAL
    if (is_array($res) && !isset($res['error'])) {
        $localTags = getLocalTags();
        foreach ($res as &$dev) {
            if (isset($localTags[$dev['_id']])) {
                // Tambahkan tag lokal ke array _tags agar muncul di tabel/peta
                if (!isset($dev['_tags'])) $dev['_tags'] = [];
                $dev['_tags'][] = $localTags[$dev['_id']];
                $dev['_local_tag'] = $localTags[$dev['_id']]; // Kirim info tag lokal spesifik untuk diedit
            }
        }
    }
    
    echo json_encode($res);
    exit;
}

// --- 2. ACTION: GET DETAIL ---
if ($action === 'get_detail') {
    $id = $_GET['id'] ?? '';
    if (!$id) { echo json_encode(['error' => 'No ID']); exit; }
    
    // REVISI: Gunakan Search by ID (lebih aman dari error 405/404 akibat karakter ID)
    $query = json_encode(['_id' => $id]);
    $endpoint = "/devices/?query=" . urlencode($query);
    $res = callGenie($endpoint);

    // Ambil item pertama dari hasil pencarian
    if (isset($res['error'])) {
        echo json_encode($res);
    } elseif (is_array($res) && count($res) > 0) {
        $dev = $res[0];
        // Inject Tag Lokal
        $localTags = getLocalTags();
        if (isset($localTags[$dev['_id']])) {
            if (!isset($dev['_tags'])) $dev['_tags'] = [];
            $dev['_tags'][] = $localTags[$dev['_id']];
            $dev['_local_tag'] = $localTags[$dev['_id']];
        }
        echo json_encode($dev);
    } else {
        echo json_encode(['error' => 'Device Not Found']);
    }
    
    exit;
}

// --- 3. ACTION: ADD TAG (YANG ANDA MINTA) ---
if ($action === 'add_tag' && $method === 'POST') {
    $id = $_POST['device_id'] ?? ''; // Jangan di-trim, biarkan apa adanya (jika ada spasi di ID)
    $sn = trim($_POST['sn'] ?? '');
    $tag = trim($_POST['tag'] ?? '');
    
    // Jika SN ada, cari ID asli dari database GenieACS (Override ID dari frontend)
    if ($sn) {
        $query = [
            '$or' => [
                ['VirtualParameters.getSerialNumber' => $sn],
                ['InternetGatewayDevice.DeviceInfo.SerialNumber' => $sn],
                ['Device.DeviceInfo.SerialNumber' => $sn]
            ]
        ];
        $searchUrl = "/devices/?query=" . urlencode(json_encode($query)) . "&projection=_id";
        $searchRes = callGenie($searchUrl);
        if (is_array($searchRes) && count($searchRes) > 0 && isset($searchRes[0]['_id'])) {
            $id = $searchRes[0]['_id'];
        }
    }

    if ($id) {
        // SIMPAN KE JSON LOKAL (Bypass GenieACS API)
        saveLocalTag($id, $tag);
        echo json_encode(['status' => 'success', 'message' => 'Tag saved locally']);
    } else {
        echo json_encode(['status' => 'error', 'message' => 'ID or Tag missing']);
    }
    exit;
}

// --- 4. ACTION: REBOOT ---
if ($action === 'reboot' && $method === 'POST') {
    $id = $_POST['device_id'] ?? '';
    if ($id) {
        $endpoint = "/devices/" . rawurlencode($id) . "/tasks?timeout=3000&connection_request";
        $res = callGenie($endpoint, 'POST', ['name' => 'reboot']);
        echo json_encode($res);
    }
    exit;
}

// --- 5. ACTION: UPDATE WIFI (Opsional) ---
if ($action === 'update_wifi' && $method === 'POST') {
    // Logika update wifi bisa ditambahkan di sini jika diperlukan
    echo json_encode(['status' => 'ok']);
    exit;
}
?>