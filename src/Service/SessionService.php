<?php

namespace App\Service;

use App\Helper\ClientIpHelper;
use MongoDB\Client;
use MongoDB\BSON\ObjectId;
use MongoDB\BSON\UTCDateTime;

class SessionService
{
    private $db;
    private $sessionsCollection;

    public function __construct()
    {
        // Reuse the central DatabaseService configuration so this works in all environments
        $dbService = DatabaseService::getInstance();
        $this->db = $dbService->getDatabase();

        // Allow collection name to be overridden by config if present
        $collectionName = method_exists($dbService, 'getCollectionName')
            ? $dbService->getCollectionName('user_sessions')
            : 'user_sessions';

        $this->sessionsCollection = $this->db->selectCollection($collectionName);
        
        // Create indexes for better performance
        $this->createIndexes();
    }

    private function createIndexes()
    {
        try {
            // Index on user_id for faster queries
            $this->sessionsCollection->createIndex(['user_id' => 1]);
            // Index on session_id for lookups
            $this->sessionsCollection->createIndex(['session_id' => 1], ['unique' => true]);
            // Index on is_active for filtering active sessions
            $this->sessionsCollection->createIndex(['is_active' => 1]);
            // Compound index for user's active sessions
            $this->sessionsCollection->createIndex(['user_id' => 1, 'is_active' => 1]);
        } catch (\Exception $e) {
            // Indexes might already exist
        }
    }

    /**
     * Get user's IP address
     */
    private function getUserIP(): string
    {
        $appConfig = require __DIR__ . '/../../config/app.php';
        $ip = ClientIpHelper::resolve($_SERVER, $appConfig['security']['trusted_proxies'] ?? []);
        
        return $ip;
    }
    
    /**
     * Get coarse location metadata without sending user IP addresses to third-party services
     */
    private function getLocationFromIP(string $ip): array
    {
        $isPublicIp = filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE) !== false;

        if (!$isPublicIp) {
            return [
                'country' => 'Local',
                'city' => 'Localhost',
                'region' => 'Private network',
                'latitude' => 0,
                'longitude' => 0,
                'timezone' => 'UTC',
                'isp' => 'Private Network'
            ];
        }

        return [
            'country' => 'Unknown',
            'city' => 'Unknown',
            'region' => '',
            'latitude' => 0,
            'longitude' => 0,
            'timezone' => 'UTC',
            'isp' => 'Unknown'
        ];
    }

    /**
     * Get browser and OS information
     */
    private function getBrowserInfo(): array
    {
        $userAgent = $_SERVER['HTTP_USER_AGENT'] ?? '';
        
        // Detect browser
        $browser = 'Unknown';
        if (preg_match('/Edge/i', $userAgent)) {
            $browser = 'Edge';
        } elseif (preg_match('/Chrome/i', $userAgent)) {
            $browser = 'Chrome';
        } elseif (preg_match('/Firefox/i', $userAgent)) {
            $browser = 'Firefox';
        } elseif (preg_match('/Safari/i', $userAgent)) {
            $browser = 'Safari';
        } elseif (preg_match('/Opera|OPR/i', $userAgent)) {
            $browser = 'Opera';
        }

        // Detect OS
        $os = 'Unknown';
        if (preg_match('/Windows NT 10/i', $userAgent)) {
            $os = 'Windows 10/11';
        } elseif (preg_match('/Windows NT 6.3/i', $userAgent)) {
            $os = 'Windows 8.1';
        } elseif (preg_match('/Windows NT 6.2/i', $userAgent)) {
            $os = 'Windows 8';
        } elseif (preg_match('/Windows NT 6.1/i', $userAgent)) {
            $os = 'Windows 7';
        } elseif (preg_match('/Windows/i', $userAgent)) {
            $os = 'Windows';
        } elseif (preg_match('/Mac OS X/i', $userAgent)) {
            $os = 'macOS';
        } elseif (preg_match('/Linux/i', $userAgent)) {
            $os = 'Linux';
        } elseif (preg_match('/Android/i', $userAgent)) {
            $os = 'Android';
        } elseif (preg_match('/iOS|iPhone|iPad/i', $userAgent)) {
            $os = 'iOS';
        }

        return [
            'browser' => $browser,
            'os' => $os,
            'user_agent' => $userAgent
        ];
    }

    /**
     * Create a new session record
     */
    public function createSession(string $userId, string $username): array
    {
        $sessionId = session_id();
        $ip = $this->getUserIP();
        $location = $this->getLocationFromIP($ip);
        $browserInfo = $this->getBrowserInfo();
        
        $sessionData = [
            'session_id' => $sessionId,
            'user_id' => $userId,
            'username' => $username,
            'ip_address' => $ip,
            'location' => $location,
            'browser' => $browserInfo['browser'],
            'os' => $browserInfo['os'],
            'user_agent' => $browserInfo['user_agent'],
            'login_time' => new UTCDateTime(),
            'last_activity' => new UTCDateTime(),
            'logout_time' => null,
            'is_active' => true,
            'created_at' => new UTCDateTime()
        ];

        try {
            $result = $this->sessionsCollection->insertOne($sessionData);
            
            return [
                'success' => true,
                'session_id' => $sessionId,
                'location' => $location,
                'browser' => $browserInfo['browser'],
                'os' => $browserInfo['os']
            ];
        } catch (\Exception $e) {
            return [
                'success' => false,
                'message' => 'Failed to create session: ' . $e->getMessage()
            ];
        }
    }

    /**
     * Update session activity
     */
    public function updateActivity(string $sessionId): bool
    {
        try {
            $result = $this->sessionsCollection->updateOne(
                ['session_id' => $sessionId, 'is_active' => true],
                ['$set' => ['last_activity' => new UTCDateTime()]]
            );
            
            return $result->getModifiedCount() > 0;
        } catch (\Exception $e) {
            return false;
        }
    }

    /**
     * Whether the server-side session record is still active for this user.
     * This record is the revocation authority for terminating other sessions.
     */
    public function isSessionActive(string $sessionId, string $userId): bool
    {
        if ($sessionId === '' || $userId === '') {
            return false;
        }

        try {
            return $this->sessionsCollection->countDocuments([
                'session_id' => $sessionId,
                'user_id' => $userId,
                'is_active' => true,
            ], ['limit' => 1]) > 0;
        } catch (\Exception $e) {
            return false;
        }
    }

    /**
     * End a session (logout)
     */
    public function endSession(string $sessionId): bool
    {
        try {
            $result = $this->sessionsCollection->updateOne(
                ['session_id' => $sessionId, 'is_active' => true],
                [
                    '$set' => [
                        'logout_time' => new UTCDateTime(),
                        'is_active' => false
                    ]
                ]
            );
            
            return $result->getModifiedCount() > 0;
        } catch (\Exception $e) {
            return false;
        }
    }

    /**
     * Get active sessions for a user
     */
    public function getActiveSessions(string $userId): array
    {
        try {
            $sessions = $this->sessionsCollection->find(
                ['user_id' => $userId, 'is_active' => true],
                ['sort' => ['login_time' => -1]]
            );
            
            $result = [];
            foreach ($sessions as $session) {
                $result[] = [
                    'session_id' => $session['session_id'],
                    'ip_address' => $session['ip_address'],
                    'location' => $session['location'],
                    'browser' => $session['browser'],
                    'os' => $session['os'],
                    'login_time' => $session['login_time']->toDateTime()->format('Y-m-d H:i:s'),
                    'last_activity' => $session['last_activity']->toDateTime()->format('Y-m-d H:i:s'),
                    'is_current' => $session['session_id'] === session_id()
                ];
            }
            
            return $result;
        } catch (\Exception $e) {
            return [];
        }
    }

    /**
     * Get all sessions for a user (active and inactive)
     */
    public function getAllSessions(string $userId, int $limit = 10): array
    {
        try {
            $sessions = $this->sessionsCollection->find(
                ['user_id' => $userId],
                [
                    'sort' => ['login_time' => -1],
                    'limit' => $limit
                ]
            );
            
            $result = [];
            foreach ($sessions as $session) {
                $loginTime = $session['login_time']->toDateTime();
                $lastActivity = $session['last_activity']->toDateTime();
                $logoutTime = $session['logout_time'] ? $session['logout_time']->toDateTime() : null;
                
                // Calculate session duration
                $duration = $logoutTime 
                    ? $logoutTime->getTimestamp() - $loginTime->getTimestamp()
                    : time() - $loginTime->getTimestamp();
                
                $result[] = [
                    'session_id' => $session['session_id'],
                    'ip_address' => $session['ip_address'],
                    'location' => $session['location'],
                    'browser' => $session['browser'],
                    'os' => $session['os'],
                    'login_time' => $loginTime->format('Y-m-d H:i:s'),
                    'last_activity' => $lastActivity->format('Y-m-d H:i:s'),
                    'logout_time' => $logoutTime ? $logoutTime->format('Y-m-d H:i:s') : null,
                    'duration_seconds' => $duration,
                    'duration_formatted' => $this->formatDuration($duration),
                    'is_active' => $session['is_active'],
                    'is_current' => $session['session_id'] === session_id()
                ];
            }
            
            return $result;
        } catch (\Exception $e) {
            return [];
        }
    }

    /**
     * Terminate other sessions for a user (keep only current session)
     */
    public function terminateOtherSessions(string $userId): int
    {
        $currentSessionId = session_id();
        
        try {
            $result = $this->sessionsCollection->updateMany(
                [
                    'user_id' => $userId,
                    'is_active' => true,
                    'session_id' => ['$ne' => $currentSessionId]
                ],
                [
                    '$set' => [
                        'logout_time' => new UTCDateTime(),
                        'is_active' => false
                    ]
                ]
            );
            
            return $result->getModifiedCount();
        } catch (\Exception $e) {
            return 0;
        }
    }

    /**
     * Clean up old inactive sessions (older than 30 days)
     */
    public function cleanupOldSessions(): int
    {
        $thirtyDaysAgo = new UTCDateTime((time() - (30 * 24 * 60 * 60)) * 1000);
        
        try {
            $result = $this->sessionsCollection->deleteMany([
                'is_active' => false,
                'logout_time' => ['$lt' => $thirtyDaysAgo]
            ]);
            
            return $result->getDeletedCount();
        } catch (\Exception $e) {
            return 0;
        }
    }

    /**
     * Format duration in human-readable format
     */
    private function formatDuration(int $seconds): string
    {
        if ($seconds < 60) {
            return $seconds . ' seconds';
        } elseif ($seconds < 3600) {
            $minutes = floor($seconds / 60);
            return $minutes . ' minute' . ($minutes > 1 ? 's' : '');
        } elseif ($seconds < 86400) {
            $hours = floor($seconds / 3600);
            $minutes = floor(($seconds % 3600) / 60);
            return $hours . ' hour' . ($hours > 1 ? 's' : '') . 
                   ($minutes > 0 ? ' ' . $minutes . ' min' : '');
        } else {
            $days = floor($seconds / 86400);
            $hours = floor(($seconds % 86400) / 3600);
            return $days . ' day' . ($days > 1 ? 's' : '') . 
                   ($hours > 0 ? ' ' . $hours . ' hour' . ($hours > 1 ? 's' : '') : '');
        }
    }
}
