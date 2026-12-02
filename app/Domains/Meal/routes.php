<?php

use App\Http\Controllers\Meal\IngredientController;
use App\Http\Controllers\Meal\MealController;
use App\Http\Controllers\Meal\MealMenuController;
use App\Http\Controllers\Meal\MealPlannerController;
use App\Http\Controllers\Meal\MealShoppingListController;
use App\Http\Controllers\Meal\SharedShoppingListController;
use App\Http\Controllers\RoutineController;
use App\Http\Controllers\ShoppingListController;
use Illuminate\Support\Facades\Route;

// Public shared list routes (no auth required) — token IS the auth.
Route::get('/shared/list/{token}/review', [SharedShoppingListController::class, 'review'])->name('shared.list.review');
Route::post('/shared/list/{token}/review', [SharedShoppingListController::class, 'confirmReview'])->middleware('throttle:20,1')->name('shared.list.review.confirm');
Route::get('/shared/list/{token}', [SharedShoppingListController::class, 'show'])->name('shared.list');
Route::post('/shared/list/{token}/toggle/{item}', [SharedShoppingListController::class, 'toggleItem'])->name('shared.list.toggle');
Route::patch('/shared/list/{token}/items/{item}/category', [SharedShoppingListController::class, 'moveCategory'])->middleware('throttle:60,1')->name('shared.list.category');
Route::post('/shared/list/{token}/items', [SharedShoppingListController::class, 'addItem'])->name('shared.list.add');
Route::post('/shared/list/{token}/reset', [SharedShoppingListController::class, 'resetTrip'])->name('shared.list.reset');

// Authed chat-style shopping list (chat-style mobile UI on top of Plan module).
Route::middleware(['auth:sanctum', 'atmosphere.teamed', 'verified'])->group(function () {
    Route::get('/shopping', [ShoppingListController::class, 'index'])->middleware('guest.profile')->name('shopping.index');
    Route::get('/shopping/current', [ShoppingListController::class, 'current'])->middleware('guest.profile')->name('shopping.current');
    Route::get('/shopping/lists', [ShoppingListController::class, 'lists'])->middleware('guest.profile')->name('shopping.lists');
    Route::post('/shopping/lists', [ShoppingListController::class, 'createList'])->name('shopping.lists.create');
    Route::post('/shopping/import', [ShoppingListController::class, 'import'])->name('shopping.import');
    Route::post('/shopping/{plan}/sessions/start', [ShoppingListController::class, 'startSession'])->name('shopping.sessions.start');
    Route::post('/shopping/{plan}/sessions/finish', [ShoppingListController::class, 'finishSession'])->name('shopping.sessions.finish');
    Route::post('/shopping/{plan}/visits/{session}/split', [ShoppingListController::class, 'splitVisit'])->name('shopping.visits.split')->whereUuid('session');
    Route::get('/shopping/{plan}/review', [ShoppingListController::class, 'review'])->name('shopping.review');
    Route::post('/shopping/{plan}/review/complete', [ShoppingListController::class, 'completeReview'])->name('shopping.review.complete');
    Route::post('/shopping/{plan}/items', [ShoppingListController::class, 'addItem'])->middleware('guest.profile')->name('shopping.items.add');
    Route::post('/shopping/{plan}/stages', [ShoppingListController::class, 'addStage'])->name('shopping.stages.add');
    Route::patch('/shopping/{plan}/stages/{stage}', [ShoppingListController::class, 'renameStage'])->name('shopping.stages.rename');
    Route::delete('/shopping/{plan}/stages/{stage}', [ShoppingListController::class, 'deleteStage'])->name('shopping.stages.delete');
    Route::patch('/shopping/{plan}/items/{item}/category', [ShoppingListController::class, 'moveItemCategory'])->middleware('guest.profile')->name('shopping.items.category');
    Route::put('/shopping/{plan}', [ShoppingListController::class, 'renameList'])->name('shopping.rename');
    Route::delete('/shopping/{plan}', [ShoppingListController::class, 'deleteList'])->name('shopping.delete');
    Route::post('/shopping/{plan}/items/{item}/cycle', [ShoppingListController::class, 'cycleItem'])->middleware('guest.profile')->name('shopping.items.cycle');
    Route::delete('/shopping/{plan}/items/{item}', [ShoppingListController::class, 'destroyItem'])->middleware('guest.profile')->name('shopping.items.destroy');
    Route::post('/shopping/{plan}/reset', [ShoppingListController::class, 'reset'])->middleware('guest.profile')->name('shopping.reset');
    Route::post('/shopping/{plan}/check-all', [ShoppingListController::class, 'checkAll'])->middleware('guest.profile')->name('shopping.check-all');
    Route::patch('/shopping/{plan}/items/{item}', [ShoppingListController::class, 'updateItem'])->middleware('guest.profile')->name('shopping.items.update');
    Route::post('/shopping/{plan}/share', [ShoppingListController::class, 'toggleShare'])->name('shopping.share');

    // Weekly routine (time-block planner) — cross-cutting agenda concern, lives under /calendar.
    Route::get('/calendar/routine', [RoutineController::class, 'index'])->name('routine.index');
    Route::get('/calendar/routine/current', [RoutineController::class, 'current'])->name('routine.current');
    Route::post('/calendar/routine/{plan}/blocks', [RoutineController::class, 'storeBlock'])->name('routine.blocks.store');
    Route::put('/calendar/routine/{plan}/blocks/{item}', [RoutineController::class, 'updateBlock'])->name('routine.blocks.update');
    Route::delete('/calendar/routine/{plan}/blocks/{item}', [RoutineController::class, 'destroyBlock'])->name('routine.blocks.destroy');
    Route::post('/calendar/routine/{plan}/copy-day', [RoutineController::class, 'copyDay'])->name('routine.copy-day');
    Route::post('/calendar/routine/{plan}/assign-day', [RoutineController::class, 'assignDay'])->name('routine.assign-day');
    Route::get('/calendar/routine/{plan}/week', [RoutineController::class, 'week'])->name('routine.week');
    Route::get('/calendar/routine/{plan}/calendar-clashes', [RoutineController::class, 'calendarClashes'])->name('routine.calendar-clashes');
    Route::put('/calendar/routine/{plan}/categories', [RoutineController::class, 'saveCategories'])->name('routine.categories');
});

Route::middleware(['auth:sanctum', 'atmosphere.teamed', 'verified', 'loger.concerns:meals'])->group(function () {
    //  Meal related routes
    Route::get('/meals/overview', MealController::class)->name('meals.overview');
    // The Recipes tab lives at '/meals'. A stale/guessed '/meals/recipes' (or any
    // non-numeric '/meals/xxx') matched the '/meals/{meal}' show route and hit
    // show(int $id) -> TypeError -> 500. Constrain {meal} to numeric so those
    // fall through to their real route or a clean 404 instead of a 500.
    Route::controller(MealController::class)->group(function () {
        Route::resource('/meals', MealController::class)->whereNumber('meal');
        Route::post('/meals/add-plan', 'addPlan')->name('meals.addPlan');
        Route::get('/meals-random', 'random')->name('meals.random');
        Route::post('/meals/{meal}/toggle-favorite', 'toggleFavorite')->name('meals.toggleFavorite');
    });

    Route::controller(MealShoppingListController::class)->group(function () {
        Route::get('/shopping-list', 'index')->name('meals.shoppingList');
        Route::put('/shopping-list', 'update')->name('meals.shoppingList.update');
        Route::post('/meals/{meal}/shopping-list', 'store')->name('meals.shoppingList.add');
        Route::post('/shopping-list/generate', 'generateFromMealPlan')->name('meals.shoppingList.generate');
        Route::post('/shopping-list/share', 'share')->name('meals.shoppingList.share');
        Route::post('/shopping-list/unshare', 'unshare')->name('meals.shoppingList.unshare');
    });

    Route::controller(IngredientController::class)->group(function () {
        Route::resource('/ingredients', IngredientController::class);
    });

    Route::resource('/meal-planner', MealPlannerController::class);

    Route::controller(MealMenuController::class)->group(function () {
        Route::get('/meals/menus/templates', 'templates')->name('meals.menus.templates');
        Route::get('/meals/menus', 'index')->name('meals.menus.index');
        Route::post('/meals/menus', 'store')->name('meals.menus.store');
        Route::post('/meals/menus/{menu}/load', 'load')->name('meals.menus.load');
        Route::delete('/meals/menus/{menu}', 'destroy')->name('meals.menus.destroy');
    });
});
