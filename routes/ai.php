<?php

use App\Http\Controllers\Mcp\McpOAuthApproveController;
use App\Http\Controllers\Mcp\McpOAuthMetadataController;
use App\Http\Controllers\Mcp\McpOAuthRegisterController;
use App\Http\Middleware\GuardGuestAccess;
use App\Http\Middleware\RequireMcpScope;
use App\Mcp\Servers\LogerSchoolServer;
use App\Mcp\Servers\LogerServer;
use App\Providers\PassportServiceProvider;
use Illuminate\Support\Facades\Route;
use Laravel\Mcp\Facades\Mcp;

// Remote MCP server for Claude Code. Clients connect with OAuth (Passport):
// they register themselves, the user approves them on /oauth/authorize.
Mcp::web('/mcp', LogerServer::class)
    ->middleware(['auth:api', 'atmosphere.teamed', GuardGuestAccess::class, RequireMcpScope::class.':'.PassportServiceProvider::READ_SCOPE.','.PassportServiceProvider::WRITE_SCOPE, 'throttle:60,1'])
    ->name('mcp.loger');

Mcp::web('/mcp-school', LogerSchoolServer::class)
    ->middleware(['auth:api', 'atmosphere.teamed', GuardGuestAccess::class, RequireMcpScope::class.':'.PassportServiceProvider::SCHOOL_READ_SCOPE, 'throttle:60,1'])
    ->name('mcp.loger.school');

// Same route names as Mcp::oauthRoutes() so its WWW-Authenticate header points here.
Route::get('/.well-known/oauth-protected-resource', [McpOAuthMetadataController::class, 'protectedResource'])
    ->name('mcp.oauth.protected-resource');
Route::get('/.well-known/oauth-protected-resource/{path}', [McpOAuthMetadataController::class, 'protectedResource'])
    ->where('path', '.*')
    ->name('mcp.oauth.protected-resource.nested');
Route::get('/.well-known/oauth-authorization-server', [McpOAuthMetadataController::class, 'authorizationServer'])
    ->name('mcp.oauth.authorization-server');
Route::get('/.well-known/oauth-authorization-server/{path}', [McpOAuthMetadataController::class, 'authorizationServer'])
    ->where('path', '.*')
    ->name('mcp.oauth.authorization-server.nested');
Route::post('/oauth/authorize/approve', [McpOAuthApproveController::class, 'approve'])
    ->middleware(['web', 'auth'])
    ->name('mcp.oauth.approve');
Route::post('/oauth/register', McpOAuthRegisterController::class)
    ->middleware('throttle:10,1')
    ->name('mcp.oauth.register');

Route::post('/oauth/register/school', McpOAuthRegisterController::class)
    ->middleware('throttle:10,1')
    ->name('mcp.school.oauth.register');
