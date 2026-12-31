# Keep manifest-declared components and basic Android entry points.
-keep class com.expensetracker.sms.MainActivity { *; }
-keep class com.expensetracker.sms.SmsReceiver { *; }
-dontwarn org.json.**
