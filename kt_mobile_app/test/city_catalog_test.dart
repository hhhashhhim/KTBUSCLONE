import 'dart:async';

import 'package:dio/dio.dart';
import 'package:flutter/material.dart';
import 'package:flutter_riverpod/flutter_riverpod.dart';
import 'package:flutter_test/flutter_test.dart';
import 'package:kt_mobile_app/features/auth/application/auth_controller.dart';
import 'package:kt_mobile_app/features/travel/application/travel_providers.dart';
import 'package:kt_mobile_app/features/travel/application/travel_calendar.dart';
import 'package:kt_mobile_app/features/travel/data/last_origin_preferences.dart';
import 'package:kt_mobile_app/features/travel/data/travel_repository.dart';
import 'package:kt_mobile_app/features/travel/domain/travel_models.dart';
import 'package:kt_mobile_app/features/travel/presentation/lovable_search_flow.dart';

const _rawalpindi = CityOption(id: 1, name: 'Rawalpindi');
const _faisalabad = CityOption(id: 3, name: 'Faisalabad');

class _CatalogRepository extends Fake implements TravelRepository {
  Completer<List<CityOption>>? pendingCities;
  int cityReads = 0;
  int destinationReads = 0;
  int scheduleReads = 0;
  List<CityOption> availableDestinations = [];

  @override
  Future<List<CityOption>> cities() async {
    cityReads++;
    return pendingCities?.future ?? Future.value([_rawalpindi]);
  }

  @override
  Future<List<CityOption>> destinations(int originId) async {
    if (originId == _faisalabad.id) return [_rawalpindi];
    destinationReads++;
    return [...availableDestinations];
  }

  @override
  Future<List<TravelSchedule>> schedules(
    SearchQuery query, {
    CancelToken? cancelToken,
  }) async {
    scheduleReads++;
    return [];
  }
}

class _Preferences extends Fake implements LastOriginPreferences {
  final saved = <int, int>{};
  Completer<int?>? pendingRead;

  @override
  Future<int?> read(int passengerId) async =>
      pendingRead?.future ?? Future.value(saved[passengerId]);

  @override
  Future<void> write(int passengerId, int originId) async {
    saved[passengerId] = originId;
  }
}

void main() {
  test(
    'the first origin selection uses live bundled pairs with no destination call',
    () async {
      final repository = _CatalogRepository();
      final cache = CityCatalogCache(repository);
      final origin = CityOption.fromJson({
        'id': 1,
        'name': 'Rawalpindi',
        'destinations': [
          {'id': 3, 'name': 'Faisalabad'},
        ],
      });
      repository.pendingCities = Completer()..complete([origin]);
      await cache.refresh(null);
      expect(cache.cached(1)!.single.name, 'Faisalabad');
      expect((await cache.refresh(1)).single.id, 3);
      repository.pendingCities = Completer()
        ..complete([
          const CityOption(id: 1, name: 'Rawalpindi', destinations: []),
        ]);
      await cache.refresh(null);
      expect(await cache.refresh(1), isEmpty);
      expect(repository.destinationReads, 0);
    },
  );

  test(
    'restores only this passenger’s origin and preloads its destinations',
    () async {
      final preferences = _Preferences()..saved[7] = _rawalpindi.id;
      final repository = _CatalogRepository()
        ..availableDestinations = [_faisalabad];
      final container = ProviderContainer(
        overrides: [
          lastOriginPreferencesProvider.overrideWithValue(preferences),
          travelRepositoryProvider.overrideWithValue(repository),
          passengerSessionProvider.overrideWithValue((
            passengerId: 7,
            generation: 1,
          )),
        ],
      );
      addTearDown(container.dispose);
      container.listen(prefetchLastDestinationsProvider, (_, _) {});
      await container.pump();
      await container.read(prefetchLastDestinationsProvider.future);
      expect(container.read(lastOriginProvider), _rawalpindi.id);
      expect(container.read(cityCatalogCacheProvider).cached(_rawalpindi.id), [
        _faisalabad,
      ]);
      container.updateOverrides([
        lastOriginPreferencesProvider.overrideWithValue(preferences),
        travelRepositoryProvider.overrideWithValue(repository),
        passengerSessionProvider.overrideWithValue((
          passengerId: 8,
          generation: 2,
        )),
      ]);
      await container.pump();
      expect(container.read(lastOriginProvider), isNull);
      expect(
        container.read(cityCatalogCacheProvider).cached(_rawalpindi.id),
        isNull,
      );
    },
  );

  test('a slow preference read cannot replace a newer manual choice', () async {
    final preferences = _Preferences()..pendingRead = Completer();
    final container = ProviderContainer(
      overrides: [
        lastOriginPreferencesProvider.overrideWithValue(preferences),
        passengerSessionProvider.overrideWithValue((
          passengerId: 7,
          generation: 1,
        )),
      ],
    );
    addTearDown(container.dispose);
    expect(container.read(lastOriginProvider), isNull);
    await container.read(lastOriginProvider.notifier).select(_faisalabad.id);
    preferences.pendingRead!.complete(_rawalpindi.id);
    await container.pump();
    expect(container.read(lastOriginProvider), _faisalabad.id);
    expect(preferences.saved[7], _faisalabad.id);
  });

  test(
    'repeating a search refetches instead of retaining old departures',
    () async {
      final repository = _CatalogRepository();
      final container = ProviderContainer(
        overrides: [travelRepositoryProvider.overrideWithValue(repository)],
      );
      addTearDown(container.dispose);
      final query = SearchQuery(
        origin: _rawalpindi,
        destination: _faisalabad,
        date: DateTime(2099),
      );
      final first = container.listen(schedulesProvider(query), (_, _) {});
      await container.read(schedulesProvider(query).future);
      first.close();
      await container.pump();
      final next = container.listen(schedulesProvider(query), (_, _) {});
      addTearDown(next.close);
      await container.read(schedulesProvider(query).future);
      expect(repository.scheduleReads, 2);
    },
  );

  test(
    'search shares the sign-in prefetch and a new session gets a new cache',
    () async {
      final repository = _CatalogRepository()..pendingCities = Completer();
      final container = ProviderContainer(
        overrides: [
          travelRepositoryProvider.overrideWithValue(repository),
          passengerSessionProvider.overrideWithValue((
            passengerId: 1,
            generation: 1,
          )),
        ],
      );
      addTearDown(container.dispose);
      final prefetch = container.read(prefetchCitiesProvider.future);
      final search = container.read(citiesProvider.future);
      expect(repository.cityReads, 1);
      repository.pendingCities!.complete([_rawalpindi]);
      await Future.wait([prefetch, search]);
      final oldCache = container.read(cityCatalogCacheProvider);
      expect(oldCache.cached(null), [_rawalpindi]);
      container.updateOverrides([
        travelRepositoryProvider.overrideWithValue(repository),
        passengerSessionProvider.overrideWithValue((
          passengerId: null,
          generation: 2,
        )),
      ]);
      expect(container.read(cityCatalogCacheProvider).cached(null), isNull);
    },
  );

  test(
    'warm origin and destination lists survive an unsuccessful refresh',
    () async {
      final repository = _CatalogRepository()
        ..availableDestinations = [_faisalabad];
      final cache = CityCatalogCache(repository);
      await cache.refresh(null);
      await cache.refresh(_rawalpindi.id);
      await cache.refresh(_faisalabad.id);
      repository.pendingCities = Completer();
      final refresh = cache.refresh(null);
      expect(cache.cached(null), [_rawalpindi]);
      expect(cache.cached(_rawalpindi.id), [_faisalabad]);
      expect(cache.cached(_faisalabad.id), [_rawalpindi]);
      repository.pendingCities!.completeError(StateError('offline'));
      await expectLater(refresh, throwsStateError);
      expect(cache.cached(null), [_rawalpindi]);
      repository.pendingCities = null;
      await cache.refresh(null);
      expect(repository.cityReads, 3);
    },
  );

  test('a new search visit reloads newly shared destinations', () async {
    final repository = _CatalogRepository();
    final container = ProviderContainer(
      overrides: [travelRepositoryProvider.overrideWithValue(repository)],
    );
    addTearDown(container.dispose);
    final firstCities = container.listen(citiesProvider, (_, _) {});
    final firstDestinations = container.listen(
      destinationsProvider(1),
      (_, _) {},
    );
    await container.read(citiesProvider.future);
    expect(await container.read(destinationsProvider(1).future), isEmpty);
    firstCities.close();
    firstDestinations.close();
    await container.pump();

    repository.availableDestinations = [_faisalabad];
    final nextCities = container.listen(citiesProvider, (_, _) {});
    final nextDestinations = container.listen(
      destinationsProvider(1),
      (_, _) {},
    );
    addTearDown(nextCities.close);
    addTearDown(nextDestinations.close);
    await container.read(citiesProvider.future);
    expect(
      (await container.read(destinationsProvider(1).future)).single.name,
      'Faisalabad',
    );
    expect(repository.cityReads, 2);
    expect(repository.destinationReads, 2);
  });

  testWidgets(
    'Search restores a saved origin only after the server confirms it',
    (tester) async {
      final repository = _CatalogRepository()..pendingCities = Completer();
      final preferences = _Preferences()..saved[7] = _rawalpindi.id;
      await tester.pumpWidget(
        ProviderScope(
          overrides: [
            lastOriginPreferencesProvider.overrideWithValue(preferences),
            travelRepositoryProvider.overrideWithValue(repository),
            passengerSessionProvider.overrideWithValue((
              passengerId: 7,
              generation: 1,
            )),
            travelCalendarProvider.overrideWith(
              (ref) async => TravelCalendar.fromServerDate('2040-05-04'),
            ),
          ],
          child: const MaterialApp(home: SearchScreen()),
        ),
      );
      await tester.pump();
      expect(find.text('Rawalpindi'), findsNothing);
      repository.pendingCities!.complete([_rawalpindi]);
      await tester.pumpAndSettle();
      expect(find.text('Rawalpindi'), findsOneWidget);
      expect(find.text('Choose city'), findsOneWidget);
      repository.pendingCities = Completer()..complete([]);
      await tester.tap(find.byTooltip('Refresh cities'));
      await tester.pumpAndSettle();
      expect(find.text('Rawalpindi'), findsNothing);
      expect(find.text('Choose city'), findsNWidgets(2));
    },
  );

  testWidgets('a warm picker stays usable and drops a withdrawn origin', (
    tester,
  ) async {
    final repository = _CatalogRepository()
      ..availableDestinations = [_faisalabad];
    final container = ProviderContainer(
      overrides: [
        travelRepositoryProvider.overrideWithValue(repository),
        travelCalendarProvider.overrideWith(
          (ref) async => TravelCalendar.fromServerDate('2040-05-04'),
        ),
      ],
    );
    addTearDown(container.dispose);
    await container.read(cityCatalogCacheProvider).refresh(null);
    repository.pendingCities = Completer();
    await tester.pumpWidget(
      UncontrolledProviderScope(
        container: container,
        child: const MaterialApp(home: SearchScreen()),
      ),
    );
    await tester.tap(find.text('Choose city').first);
    await tester.pumpAndSettle();
    await tester.tap(find.text('Rawalpindi'));
    await tester.pumpAndSettle();
    await tester.tap(find.text('Choose city'));
    await tester.pumpAndSettle();
    await tester.tap(find.text('Faisalabad'));
    await tester.pumpAndSettle();
    expect(find.text('Faisalabad'), findsOneWidget);
    await tester.tap(find.text('Rawalpindi'));
    await tester.pumpAndSettle();
    repository.pendingCities!.complete([]);
    await tester.pumpAndSettle();
    expect(find.text('Rawalpindi'), findsNothing);
    expect(find.text('Faisalabad'), findsNothing);
    expect(find.text('Choose city'), findsNWidgets(2));
  });

  testWidgets('last city stays above the keyboard and the navigation bar', (
    tester,
  ) async {
    tester.view.devicePixelRatio = 1;
    tester.view.physicalSize = const Size(400, 800);
    tester.view.viewPadding = const FakeViewPadding(top: 32, bottom: 48);
    addTearDown(tester.view.reset);
    final cities = List.generate(
      20,
      (i) => CityOption(id: i + 1, name: 'City ${i + 1}'),
    );
    final repository = _CatalogRepository()
      ..pendingCities = (Completer<List<CityOption>>()..complete(cities));
    await tester.pumpWidget(
      ProviderScope(
        overrides: [
          travelRepositoryProvider.overrideWithValue(repository),
          travelCalendarProvider.overrideWith(
            (ref) async => TravelCalendar.fromServerDate('2040-05-04'),
          ),
        ],
        child: const MaterialApp(home: SearchScreen()),
      ),
    );
    await tester.pumpAndSettle();
    await tester.tap(find.text('Choose city').first);
    for (final keyboardHeight in [280.0, 0.0]) {
      tester.view.viewInsets = FakeViewPadding(bottom: keyboardHeight);
      tester.view.padding = FakeViewPadding(
        top: 32,
        bottom: keyboardHeight == 0 ? 48 : 0,
      );
      await tester.pumpAndSettle();
      final lastCity = find.widgetWithText(ListTile, 'City 20');
      await tester.scrollUntilVisible(
        lastCity,
        240,
        scrollable: find
            .descendant(
              of: find.byType(ListView),
              matching: find.byType(Scrollable),
            )
            .last,
      );
      expect(
        tester.getBottomRight(lastCity).dy,
        lessThanOrEqualTo(800 - (keyboardHeight == 0 ? 48 : keyboardHeight)),
      );
    }
    await tester.tap(find.text('City 20'));
    await tester.pumpAndSettle();
    expect(find.text('Choose departure city'), findsNothing);
    expect(find.text('City 20'), findsOneWidget);
  });

  testWidgets('refresh cities reloads the catalog without restarting the app', (
    tester,
  ) async {
    final repository = _CatalogRepository();
    await tester.pumpWidget(
      ProviderScope(
        overrides: [
          travelRepositoryProvider.overrideWithValue(repository),
          travelCalendarProvider.overrideWith(
            (ref) async => TravelCalendar.fromServerDate('2040-05-04'),
          ),
        ],
        child: const MaterialApp(home: SearchScreen()),
      ),
    );
    await tester.pumpAndSettle();
    expect(repository.cityReads, 1);
    await tester.tap(find.byTooltip('Refresh cities'));
    await tester.pumpAndSettle();
    expect(repository.cityReads, 2);
    expect(tester.takeException(), isNull);
  });
}
