package com.expensetracker.sms;

import android.Manifest;
import android.app.Activity;
import android.content.pm.PackageManager;
import android.os.Bundle;
import android.text.InputType;
import android.widget.Button;
import android.widget.EditText;
import android.widget.TextView;
import android.widget.Toast;

import androidx.core.app.ActivityCompat;
import androidx.core.content.ContextCompat;

import java.net.HttpURLConnection;
import java.net.URL;

public class MainActivity extends Activity {

    private static final int SMS_PERMISSION_CODE = 100;
    private EditText apiTokenInput, serverUrlInput;
    private TextView statusText, logText;

    @Override
    protected void onCreate(Bundle savedInstanceState) {
        super.onCreate(savedInstanceState);
        setContentView(R.layout.activity_main);

        apiTokenInput = findViewById(R.id.apiTokenInput);
        serverUrlInput = findViewById(R.id.serverUrlInput);
        Button saveBtn = findViewById(R.id.saveBtn);
        Button testBtn = findViewById(R.id.testBtn);
        Button statusBtn = findViewById(R.id.statusBtn);
        statusText = findViewById(R.id.statusText);
        logText = findViewById(R.id.logText);

        apiTokenInput.setInputType(InputType.TYPE_CLASS_TEXT | InputType.TYPE_TEXT_VARIATION_PASSWORD);
        apiTokenInput.setText(SecurePrefs.getToken(this));
        serverUrlInput.setText(SecurePrefs.getServerUrl(this));

        saveBtn.setOnClickListener(v -> saveConfig());
        testBtn.setOnClickListener(v -> testConnection());
        statusBtn.setOnClickListener(v -> showStatus());

        requestSmsPermission();
    }

    private static String normalizeUrl(String raw) {
        String url = raw == null ? "" : raw.trim();
        while (url.endsWith("/")) url = url.substring(0, url.length() - 1);
        return url;
    }

    private static boolean isHttpUrl(String url) {
        return url.startsWith("https://") || url.startsWith("http://");
    }

    private void saveConfig() {
        String serverUrl = normalizeUrl(serverUrlInput.getText().toString());
        String token = apiTokenInput.getText().toString().trim();
        if (!isHttpUrl(serverUrl) || token.isEmpty()) {
            Toast.makeText(this, "Enter a valid server URL and API token.", Toast.LENGTH_SHORT).show();
            return;
        }
        if (SecurePrefs.saveConfig(this, token, serverUrl)) {
            Toast.makeText(this, "Config saved securely.", Toast.LENGTH_SHORT).show();
        } else {
            Toast.makeText(this, "Could not secure the token. Try again.", Toast.LENGTH_SHORT).show();
        }
    }

    private void testConnection() {
        String serverUrl = normalizeUrl(serverUrlInput.getText().toString());
        String token = apiTokenInput.getText().toString().trim();
        if (!isHttpUrl(serverUrl) || token.isEmpty()) {
            statusText.setText("Enter a valid server URL and API token.");
            return;
        }
        new Thread(() -> {
            HttpURLConnection conn = null;
            try {
                URL url = new URL(serverUrl + "/api/sms_api.php?action=get_stats");
                conn = (HttpURLConnection) url.openConnection();
                conn.setRequestMethod("GET");
                conn.setConnectTimeout(10000);
                conn.setReadTimeout(10000);
                conn.setRequestProperty("Accept", "application/json");
                conn.setRequestProperty("Authorization", "Bearer " + token);
                int responseCode = conn.getResponseCode();
                runOnUiThread(() -> {
                    if (responseCode == 200) {
                        statusText.setText("Connected!");
                        statusText.setTextColor(0xFF00FF41);
                    } else {
                        statusText.setText("Failed: " + responseCode);
                        statusText.setTextColor(0xFFFF4444);
                    }
                });
            } catch (Exception e) {
                runOnUiThread(() -> {
                    statusText.setText("Connection error.");
                    statusText.setTextColor(0xFFFF4444);
                });
            } finally {
                if (conn != null) conn.disconnect();
            }
        }).start();
    }

    private void showStatus() {
        String token = SecurePrefs.getToken(this);
        String url = SecurePrefs.getServerUrl(this);
        logText.setText("Server: " + (url.isEmpty() ? "Not set" : url) +
                "\nToken: " + (token.isEmpty() ? "Not set" : "configured (hidden)"));
    }

    private void requestSmsPermission() {
        if (ContextCompat.checkSelfPermission(this, Manifest.permission.RECEIVE_SMS)
                != PackageManager.PERMISSION_GRANTED) {
            ActivityCompat.requestPermissions(this,
                    new String[]{
                            Manifest.permission.RECEIVE_SMS,
                            Manifest.permission.READ_SMS
                    }, SMS_PERMISSION_CODE);
        }
    }

    @Override
    public void onRequestPermissionsResult(int requestCode, String[] permissions, int[] grantResults) {
        super.onRequestPermissionsResult(requestCode, permissions, grantResults);
        if (requestCode == SMS_PERMISSION_CODE) {
            if (grantResults.length > 0 && grantResults[0] == PackageManager.PERMISSION_GRANTED) {
                Toast.makeText(this, "SMS permission granted. Listening for bank SMS...", Toast.LENGTH_LONG).show();
            } else {
                Toast.makeText(this, "SMS permission required for auto-detection", Toast.LENGTH_LONG).show();
            }
        }
    }
}
