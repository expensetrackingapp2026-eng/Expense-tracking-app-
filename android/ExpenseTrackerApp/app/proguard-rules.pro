# Keep app data models and Retrofit service definitions used through
# reflection and generic signatures.
-keep class com.expensetracker.app.data.** { *; }
-keepattributes Signature, InnerClasses, EnclosingMethod, *Annotation*

# Room generated implementations and entities.
-keep class * extends androidx.room.RoomDatabase { *; }
-keep @androidx.room.Entity class * { *; }
-dontwarn javax.annotation.**
