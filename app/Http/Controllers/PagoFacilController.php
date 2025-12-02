<?php

namespace App\Http\Controllers;

use App\Models\Pago;
use App\Models\Venta;
use App\Models\DetalleVenta;
use App\Models\Producto;
use GuzzleHttp\Client;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\DB;
use Illuminate\Http\Request;
use Inertia\Inertia;

class PagoFacilController extends Controller
{
    /**
     * Generar QR MasterQR - VERSIÓN PARA INERTIA
     */
    public function generarCobro(Request $request)
    {
        try {
            // Validar datos requeridos
            $request->validate([
                'productos' => 'required|array',
                'tnMonto' => 'required|numeric|min:0.1',
                'tcRazonSocial' => 'required|string',
                'tcCiNit' => 'required|string',
                'tnTelefono' => 'required|string',
                'medio_pago' => 'required|string|in:qr,tigo_money'
            ]);

            // ============================
            // 1️⃣ LOGIN para obtener el token
            // ============================
            $client = new Client();

            $headersLogin = [
                'tcTokenService' => '51247fae280c20410824977b0781453df59fad5b23bf2a0d14e884482f91e09078dbe5966e0b970ba696ec4caf9aa5661802935f86717c481f1670e63f35d504a62547a9de71bfc76be2c2ae01039ebcb0f74a96f0f1f56542c8b51ef7a2a6da9ea16f23e52ecc4485b69640297a5ec6a701498d2f0e1b4e7f4b7803bf5c2eba',
                'tcTokenSecret'  => '0C351C6679844041AA31AF9C',
                'Accept'         => 'application/json',
            ];

            $responseLogin = $client->post('https://masterqr.pagofacil.com.bo/api/services/v2/login', [
                'headers' => $headersLogin
            ]);

            $loginData = json_decode($responseLogin->getBody()->getContents(), true);

            Log::info('🔍 Respuesta de login PagoFácil:', $loginData);

            $bearerToken = $loginData['values']['accessToken'] ?? null;

            if (!$bearerToken) {
                throw new \Exception('Error al obtener token de PagoFácil MasterQR');
            }

            Log::info('✅ Token obtenido correctamente', ['token' => $bearerToken]);

            // ============================
            // 2️⃣ GENERAR EL QR CON LOS DATOS CORRECTOS
            // ============================
            $headersQR = [
                'Content-Type'  => 'application/json',
                'Authorization' => 'Bearer ' . $bearerToken,
            ];

            $paymentNumber = "PAGO" . rand(1000, 9999) . time();
            
            // Determinar el método de pago para PagoFácil
            $paymentMethod = $request->medio_pago === 'qr' ? 4 : 3; // 4=QR, 3=Tigo Money
            $metodoPago = $request->medio_pago === 'qr' ? 'QR' : 'TIGO_MONEY';

            $bodyQR = [
                "paymentMethod" => $paymentMethod,
                "clientName"    => $request->tcRazonSocial,
                "documentType"  => 1,
                "documentId"    => $request->tcCiNit,
                "phoneNumber"   => $request->tnTelefono,
                "email"         => $request->tcCorreo ?? "correo@ejemplo.com",
                "paymentNumber" => $paymentNumber,
                "amount"        => (float)$request->tnMonto,
                "currency"      => 2,
                "clientCode"    => "CLI" . time(), // Código temporal para el QR
                "callbackUrl"   => route('pagos.callback'),
                "orderDetail"   => [
                    [
                        "serial"   => 1,
                        "product"  => "Compra - " . $request->tcRazonSocial,
                        "quantity" => 1,
                        "price"    => (float)$request->tnMonto,
                        "discount" => 0,
                        "total"    => (float)$request->tnMonto,
                    ]
                ]
            ];

            Log::info('📦 Datos enviados a generate-qr:', $bodyQR);

            $responseQR = $client->post('https://masterqr.pagofacil.com.bo/api/services/v2/generate-qr', [
                'headers' => $headersQR,
                'json'    => $bodyQR,
            ]);

            $dataQR = json_decode($responseQR->getBody()->getContents(), true);

            Log::info('🔍 Respuesta generate-qr:', $dataQR);

            $qrBase64 = $dataQR['values']['qrBase64'] ?? null;
            $transactionId = $dataQR['values']['transactionId'] ?? null;

            if (!$qrBase64) {
                throw new \Exception('No se pudo generar el QR: ' . ($dataQR['message'] ?? 'Sin mensaje'));
            }

            // ============================
            // 3️⃣ RETORNAR A VISTA INERTIA CON EL QR
            // ============================
            return Inertia::render('VentaCliente/Detalle', [
                'qrImage' => "data:image/png;base64," . $qrBase64,
                'transactionId' => $transactionId,
                'message' => $metodoPago === 'QR' ? 'QR generado correctamente' : 'Código Tigo Money generado correctamente',
                'metodo_pago' => $metodoPago,
                'success' => true
            ]);

        } catch (\Throwable $th) {
            Log::error('❌ Error en generarCobro MasterQR:', [
                'mensaje' => $th->getMessage(),
                'linea'   => $th->getLine(),
                'trace'   => $th->getTraceAsString()
            ]);

            // Retornar a la vista con error
            return Inertia::render('VentaCliente/Detalle', [
                'success' => false,
                'message' => $th->getMessage()
            ]);
        }
    }
    public function consultar(Request $request)
    {
        try {
            $request->validate([
                'nroTransaccion' => 'required|string'
            ]);

            $client = new Client();

            // ============================
            // 1️⃣ LOGIN para obtener token
            // ============================
            $headersLogin = [
                'tcTokenService' => '51247fae280c20410824977b0781453df59fad5b23bf2a0d14e884482f91e09078dbe5966e0b970ba696ec4caf9aa5661802935f86717c481f1670e63f35d504a62547a9de71bfc76be2c2ae01039ebcb0f74a96f0f1f56542c8b51ef7a2a6da9ea16f23e52ecc4485b69640297a5ec6a701498d2f0e1b4e7f4b7803bf5c2eba',
                'tcTokenSecret'  => '0C351C6679844041AA31AF9C',
                'Accept'         => 'application/json',
            ];

            $responseLogin = $client->post('https://masterqr.pagofacil.com.bo/api/services/v2/login', [
                'headers' => $headersLogin
            ]);

            $loginData = json_decode($responseLogin->getBody()->getContents(), true);
            $bearerToken = $loginData['values']['accessToken'] ?? null;

            if (!$bearerToken) {
                throw new \Exception('Error al obtener token de PagoFácil MasterQR');
            }

            // ============================
            // 2️⃣ CONSULTAR TRANSACCIÓN
            // ============================
            $headersQuery = [
                'Content-Type'  => 'application/json',
                'Authorization' => 'Bearer ' . $bearerToken,
            ];

            Log::info('🔍 Consultando transacción:', ['transactionId' => $request->nroTransaccion]);

            $bodyQuery = [
                'pagofacilTransactionId' => $request->nroTransaccion,
            ];

            $responseQuery = $client->post('https://masterqr.pagofacil.com.bo/api/services/v2/query-transaction', [
                'headers' => $headersQuery,
                'json'    => $bodyQuery,
            ]);

            $dataQuery = json_decode($responseQuery->getBody()->getContents(), true);

            Log::info('🔍 Respuesta de consulta:', $dataQuery);

            $estado = $dataQuery['values']['paymentStatus'] ?? 'Desconocido';
            $metodoPago = $dataQuery['values']['paymentMethodId'] ?? 'Desconocido';
            
            // Buscar el pago por transaction_id
            $pago = Pago::where('transaction_id', $request->nroTransaccion)->first();

            if ($estado == "2" || $estado == "5" || $estado == 2 || $estado == 5) {
                Log::info('✅ Pago confirmado:', [
                    'estado' => $estado,
                    'transaction_id' => $request->nroTransaccion
                ]);

                if ($pago) {
                    $pago->estado = 2; // Marcamos como pagado
                    $pago->metodopago = $metodoPago;
                    $pago->save();
                    
                    Log::info('✅ Pago marcado como pagado en la base de datos', [
                        'pago_id' => $pago->id,
                        'venta_id' => $pago->venta_id
                    ]);

                    // Obtenemos la venta asociada al pago
                    $venta = $pago->venta;

                    if ($venta) {
                        $venta->estado = 2; // Marcamos la venta como pagada
                        $venta->save();

                        Log::info('✅ Venta marcada como pagada', ['venta_id' => $venta->id]);
                    }

                    return response()->json([
                        'status' => 'success',
                        'estado' => $estado,
                        'estado_descripcion' => 'PAGADO',
                        'message' => 'Pago confirmado exitosamente'
                    ]);

                } else {
                    Log::warning('⚠️ No se encontró el pago con transaction_id', [
                        'transaction_id' => $request->nroTransaccion
                    ]);
                    
                    return response()->json([
                        'status' => 'error',
                        'message' => 'Pago no encontrado en el sistema'
                    ], 404);
                }

            } else {
                Log::info('ℹ️ Pago aún no confirmado:', [
                    'estado' => $estado,
                    'transaction_id' => $request->nroTransaccion
                ]);

                return response()->json([
                    'status' => 'pending',
                    'estado' => $estado,
                    'estado_descripcion' => 'PENDIENTE',
                    'message' => 'Pago aún no confirmado'
                ]);
            }

        } catch (\Throwable $th) {
            Log::error('❌ Error en consultarTransaccion MasterQR:', [
                'mensaje' => $th->getMessage(),
                'linea'   => $th->getLine(),
                'trace'   => $th->getTraceAsString()
            ]);

            return response()->json([
                'status'  => 'error',
                'message' => $th->getMessage()
            ], 500);
        }
    }

    /**
     * Endpoint para callback de PagoFácil (webhook)
     */
    public function callback(Request $request)
    {
        try {
            Log::info('🔔 Callback recibido de PagoFácil:', $request->all());

            // Aquí procesarías el callback automático de PagoFácil
            // Similar a la función consultar pero triggered por webhook

            return response()->json(['status' => 'received']);

        } catch (\Throwable $th) {
            Log::error('❌ Error en callback PagoFácil:', [
                'mensaje' => $th->getMessage()
            ]);

            return response()->json(['status' => 'error'], 500);
        }
    }
}