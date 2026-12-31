package com.expensetracker.app.data

import android.content.Context
import androidx.room.Dao
import androidx.room.Database
import androidx.room.Entity
import androidx.room.Insert
import androidx.room.OnConflictStrategy
import androidx.room.PrimaryKey
import androidx.room.Query
import androidx.room.Room
import androidx.room.RoomDatabase

@Entity(tableName = "cached_snapshots")
data class CachedSnapshotEntity(
    @PrimaryKey val key: String,
    val json: String,
    val updatedAt: Long,
)

@Entity(tableName = "cached_transactions")
data class CachedTransactionsEntity(
    @PrimaryKey val cacheKey: String,
    val json: String,
    val updatedAt: Long,
)

@Dao
interface CacheDao {
    @Query("SELECT * FROM cached_snapshots WHERE `key` = :key LIMIT 1")
    suspend fun snapshot(key: String): CachedSnapshotEntity?

    @Insert(onConflict = OnConflictStrategy.REPLACE)
    suspend fun saveSnapshot(entity: CachedSnapshotEntity)

    @Query("SELECT * FROM cached_transactions WHERE cacheKey = :key LIMIT 1")
    suspend fun transactions(key: String): CachedTransactionsEntity?

    @Insert(onConflict = OnConflictStrategy.REPLACE)
    suspend fun saveTransactions(entity: CachedTransactionsEntity)

    @Query("DELETE FROM cached_transactions")
    suspend fun clearTransactions()

    @Query("DELETE FROM cached_snapshots WHERE `key` IN ('dashboard', 'meta')")
    suspend fun clearVolatileSnapshots()
}

@Database(
    entities = [CachedSnapshotEntity::class, CachedTransactionsEntity::class],
    version = 1,
    exportSchema = false,
)
abstract class AppDatabase : RoomDatabase() {
    abstract fun cacheDao(): CacheDao

    companion object {
        @Volatile private var instance: AppDatabase? = null

        fun getInstance(context: Context): AppDatabase =
            instance ?: synchronized(this) {
                instance ?: Room.databaseBuilder(
                    context.applicationContext,
                    AppDatabase::class.java,
                    "expense_tracker_cache.db",
                ).fallbackToDestructiveMigration().build().also { instance = it }
            }
    }
}
