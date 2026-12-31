package com.expensetracker.sms;

import android.content.BroadcastReceiver;
import android.content.Context;
import android.content.Intent;
import android.os.Bundle;
import android.telephony.SmsMessage;
import android.util.Log;

import org.json.JSONObject;

import java.io.OutputStream;
import java.net.HttpURLConnection;
import java.net.URL;
import java.nio.charset.StandardCharsets;

public class SmsReceiver extends BroadcastReceiver {

    private static final String TAG = "ExpenseTracker";
    private static final String[] BANK_SENDERS = {
        "SBIINB", "VK-SBIINB", "HDFCBK", "AD-HDFCBK", "VM-HDFCBK",
        "ICICIB", "VM-ICICIB", "BZ-ICICIB", "AXISBK", "BZ-AXISBK",
        "KOTAKB", "BZ-KOTAKB", "BOBMBK", "BZ-BOBMBK", "PNBINB",
        "BZ-PNBINB", "IDBIBK", "BZ-IDBIBK", "CANBK", "BZ-CANBK"
    };

    @Override
    public void onReceive(Context context, Intent intent) {
        Bundle bundle = intent.getExtras();
        if (bundle == null) return;

        Object[] pdus = (Object[]) bundle.get("pdus");
        String format = bundle.getString("format");
        if (pdus == null) return;

        String serverUrl = SecurePrefs.getServerUrl(context);
        String token = SecurePrefs.getToken(context);
        if (serverUrl.isEmpty() || token.isEmpty()) {
            Log.d(TAG, "Not configured. Skipping SMS.");
            return;
        }

        for (Object pdu : pdus) {
            SmsMessage sms = SmsMessage.createFromPdu((byte[]) pdu, format);
            String sender = sms.getOriginatingAddress();
            String body = sms.getMessageBody();

            if (sender == null || body == null) continue;

            boolean isBankSms = false;
            String senderUpper = sender.toUpperCase();
            for (String bankSender : BANK_SENDERS) {
                if (senderUpper.contains(bankSender)) {
                    isBankSms = true;
                    break;
                }
            }

            if (!isBankSms) {
                Log.d(TAG, "Non-bank SMS skipped.");
                continue;
            }

            Log.d(TAG, "Bank SMS detected. Sending to server.");
            sendToServer(serverUrl, token, sender, body);
        }
    }

    private void sendToServer(String serverUrl, String token, String sender, String body) {
        new Thread(() -> {
            HttpURLConnection conn = null;
            try {
                URL url = new URL(serverUrl + "/api/sms_api.php?action=receive_sms");
                conn = (HttpURLConnection) url.openConnection();
                conn.setRequestMethod("POST");
                conn.setRequestProperty("Content-Type", "application/json");
                conn.setRequestProperty("Accept", "application/json");
                conn.setRequestProperty("Authorization", "Bearer " + token);
                conn.setDoOutput(true);
                conn.setConnectTimeout(10000);
                conn.setReadTimeout(10000);

                JSONObject json = new JSONObject();
                json.put("sender", sender);
                json.put("body", body);

                try (OutputStream os = conn.getOutputStream()) {
                    os.write(json.toString().getBytes(StandardCharsets.UTF_8));
                }

                int responseCode = conn.getResponseCode();
                Log.d(TAG, "Server response: " + responseCode);
            } catch (Exception e) {
                Log.e(TAG, "Send error: " + e.getClass().getSimpleName());
            } finally {
                if (conn != null) conn.disconnect();
            }
        }).start();
    }
}
