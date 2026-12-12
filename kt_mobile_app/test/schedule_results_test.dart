import 'dart:async';
import 'dart:io';
import 'dart:ui' as ui;

import 'package:dio/dio.dart';
import 'package:flutter/material.dart';
import 'package:flutter/rendering.dart';
import 'package:flutter/services.dart';
import 'package:flutter_riverpod/flutter_riverpod.dart';
import 'package:flutter_test/flutter_test.dart';
import 'package:go_router/go_router.dart';
import 'package:kt_mobile_app/core/theme/app_theme.dart';
import 'package:kt_mobile_app/features/auth/application/auth_controller.dart';
import 'package:kt_mobile_app/features/travel/application/travel_providers.dart';
import 'package:kt_mobile_app/features/travel/data/travel_repository.dart';
import 'package:kt_mobile_app/features/travel/domain/travel_models.dart';
import 'package:kt_mobile_app/features/travel/presentation/lovable_search_flow.dart';
import 'package:kt_mobile_app/features/travel/presentation/schedule_result_card.dart';
import 'package:kt_mobile_app/features/travel/presentation/search_flow.dart'
    as legacy;

const _origin = CityOption(id: 1, name: 'Karachi');
const _destination = CityOption(id: 2, name: 'Rawalpindi');

class _SeatRequests implements TravelRepository {
  final requestedSchedules = <TravelSchedule>[];
  final responses = <Completer<SeatLayoutResult>>[];
  final tokens = <CancelToken?>[];

  @override
  Future<SeatLayoutResult> seats(
    TravelSchedule schedule,
    SearchQuery query, {
    CancelToken? cancelToken,
  }) {
    requestedSchedules.add(schedule);
    tokens.add(cancelToken);
    final response = Completer<SeatLayoutResult>();
    responses.add(response);
    return response.future;
  }

  @override
  dynamic noSuchMethod(Invocation invocation) => super.noSuchMethod(invocation);
}

TravelSchedule _schedule({
  int id = 1,
  int hour = 11,
  double amount = 12950,
  double original = 13950,
  bool noFare = false,
  int availableSeats = 25,
  int availableSpecialSeats = 0,
  Duration? journey,
}) => TravelSchedule(
  id: id,
  scheduleDetailId: id,
  origin: _origin,
  destination: _destination,
  departureAt: DateTime(2099, 10, 30, hour),
  arrivalAt: journey == null ? null : DateTime(2099, 10, 30, hour).add(journey),
  busClassName: '2*1 Business & 2*2 Executive | 42 seats',
  availableSeats: availableSeats,
  availableSpecialSeats: availableSpecialSeats,
  totalSeats: 42,
  fares: noFare
      ? []
      : [
          const FareOption(
            classId: 2,
            className: 'Business',
            amount: 15000,
            originalAmount: 16000,
          ),
          FareOption(
            classId: 1,
            className: 'Executive',
            amount: amount,
            originalAmount: original,
          ),
        ],
);

Future<void> _showCard(
  WidgetTester tester,
  TravelSchedule schedule, {
  double width = 390,
  double scale = 1,
}) async {
  tester.view.devicePixelRatio = 1;
  tester.view.physicalSize = Size(width, 1000);
  addTearDown(tester.view.resetPhysicalSize);
  addTearDown(tester.view.resetDevicePixelRatio);
  await tester.pumpWidget(
    MaterialApp(
      theme: AppTheme.light.copyWith(
        textTheme: AppTheme.light.textTheme.apply(fontFamily: 'Roboto'),
        filledButtonTheme: FilledButtonThemeData(
          style: AppTheme.light.filledButtonTheme.style!.copyWith(
            textStyle: const WidgetStatePropertyAll(
              TextStyle(
                fontFamily: 'Roboto',
                fontSize: 15,
                fontWeight: FontWeight.w700,
              ),
            ),
          ),
        ),
      ),
      builder: (context, child) => MediaQuery(
        data: MediaQuery.of(
          context,
        ).copyWith(textScaler: TextScaler.linear(scale)),
        child: child!,
      ),
      home: Scaffold(
        body: SingleChildScrollView(
          padding: const EdgeInsets.all(16),
          child: RepaintBoundary(
            key: const ValueKey('schedule-card-preview'),
            child: ScheduleResultCard(schedule: schedule, onTap: () {}),
          ),
        ),
      ),
    ),
  );
  await tester.pumpAndSettle();
}

void main() {
  TestWidgetsFlutterBinding.ensureInitialized();
  setUpAll(() async {
    final fonts = Directory(
      Platform.environment['FLUTTER_ROOT']!,
    ).uri.resolve('bin/cache/artifacts/material_fonts/');
    final loader = FontLoader('Roboto');
    for (final weight in ['Regular', 'Bold', 'Black']) {
      loader.addFont(
        File.fromUri(
          fonts.resolve('Roboto-$weight.ttf'),
        ).readAsBytes().then((bytes) => ByteData.sublistView(bytes)),
      );
    }
    await loader.load();
    final icons = FontLoader('MaterialIcons');
    icons.addFont(
      File.fromUri(
        fonts.resolve('MaterialIcons-Regular.otf'),
      ).readAsBytes().then((bytes) => ByteData.sublistView(bytes)),
    );
    await icons.load();
  });

  testWidgets(
    'discount belongs to the displayed fare class, with amenity labels',
    (tester) async {
      await _showCard(tester, _schedule());
      expect(find.text('PKR 12,950'), findsOneWidget);
      expect(
        tester.widget<Text>(find.text('PKR 13,950')).style?.decoration,
        TextDecoration.lineThrough,
      );
      expect(find.text('PKR 16,000'), findsNothing);
      expect(find.text('per passenger'), findsOneWidget);
      for (final label in [
        'Wi-Fi',
        'Charging',
        'Meals',
        'Reclining seats',
        'Entertainment',
        'Luggage',
      ]) {
        expect(find.byTooltip(label), findsOneWidget);
      }
      expect(tester.takeException(), isNull);
    },
  );

  for (final original in [12950.0, 12000.0]) {
    testWidgets('equal or surcharged fare $original has no false discount', (
      tester,
    ) async {
      await _showCard(tester, _schedule(original: original));
      expect(find.text('PKR 12,950'), findsOneWidget);
      expect(
        find.byWidgetPredicate(
          (widget) =>
              widget is Text &&
              widget.style?.decoration == TextDecoration.lineThrough,
        ),
        findsNothing,
      );
    });
  }

  testWidgets('estimated arrival and rounded duration show overnight travel', (
    tester,
  ) async {
    await _showCard(
      tester,
      _schedule(hour: 18, journey: const Duration(hours: 18, minutes: 20)),
    );
    expect(find.text('6:00 PM', findRichText: true), findsOneWidget);
    expect(find.text('12:20 PM', findRichText: true), findsOneWidget);
    expect(find.text('Estimated · +1 day'), findsOneWidget);
    expect(find.text('18 hr 30 min'), findsOneWidget);
    expect(tester.takeException(), isNull);
  });

  testWidgets('missing arrival does not invent an estimate or duration', (
    tester,
  ) async {
    await _showCard(tester, _schedule());
    expect(find.text('—', findRichText: true), findsOneWidget);
    expect(find.textContaining('Estimated'), findsNothing);
    expect(find.textContaining(' hr'), findsNothing);
  });

  testWidgets('missing fare does not offer a free booking', (tester) async {
    await _showCard(tester, _schedule(noFare: true));
    expect(find.text('Fare unavailable'), findsOneWidget);
    expect(
      tester.widget<FilledButton>(find.byType(FilledButton)).onPressed,
      isNull,
    );
  });

  for (final count in [1, 3]) {
    testWidgets('shows $count available special discount seats', (
      tester,
    ) async {
      final semantics = tester.ensureSemantics();
      await _showCard(tester, _schedule(availableSpecialSeats: count));
      final label = '$count special discount ${count == 1 ? 'seat' : 'seats'}';
      expect(find.text('25 seats left'), findsOneWidget);
      expect(find.text(label), findsOneWidget);
      expect(
        find.bySemanticsLabel(RegExp(RegExp.escape('$label available'))),
        findsOneWidget,
      );
      semantics.dispose();
      expect(find.text('PKR 12,950'), findsOneWidget);
      expect(tester.takeException(), isNull);
      final previewPath = Platform.environment['SCHEDULE_CARD_PREVIEW'];
      if (count == 3 && previewPath != null) {
        final boundary = tester.renderObject<RenderRepaintBoundary>(
          find.byKey(const ValueKey('schedule-card-preview')),
        );
        await tester.runAsync(() async {
          final image = await boundary.toImage(pixelRatio: 2);
          final data = await image.toByteData(format: ui.ImageByteFormat.png);
          await File(previewPath).writeAsBytes(data!.buffer.asUint8List());
          image.dispose();
        });
      }
    });
  }

  testWidgets('hides special count for ordinary, sold out or unpriced trips', (
    tester,
  ) async {
    for (final schedule in [
      _schedule(),
      _schedule(availableSeats: 0, availableSpecialSeats: 3),
      _schedule(noFare: true, availableSpecialSeats: 3),
    ]) {
      await _showCard(tester, schedule);
      expect(find.textContaining('special discount'), findsNothing);
    }
  });

  testWidgets('original search flow also shows only positive special counts', (
    tester,
  ) async {
    final query = SearchQuery(
      origin: _origin,
      destination: _destination,
      date: DateTime(2099, 10, 30),
    );
    await tester.pumpWidget(
      ProviderScope(
        overrides: [
          schedulesProvider(query).overrideWith(
            (ref) async => [
              _schedule(availableSpecialSeats: 3),
              _schedule(id: 2),
              _schedule(id: 3, availableSeats: 0, availableSpecialSeats: 3),
            ],
          ),
        ],
        child: MaterialApp(
          theme: AppTheme.light,
          home: legacy.ScheduleResultsScreen(query: query),
        ),
      ),
    );
    await tester.pumpAndSettle();
    expect(find.text('3 special discount seats'), findsOneWidget);
    expect(tester.takeException(), isNull);
  });

  for (final size in [
    (width: 360.0, scale: 1.0),
    (width: 390.0, scale: 1.3),
    (width: 320.0, scale: 1.8),
  ]) {
    testWidgets(
      'fare and action fit at width ${size.width}, scale ${size.scale}',
      (tester) async {
        await _showCard(
          tester,
          _schedule(
            amount: 12950.75,
            availableSpecialSeats: 12,
            journey: const Duration(hours: 18, minutes: 20),
          ),
          width: size.width,
          scale: size.scale,
        );
        expect(find.text('PKR 12,950.75'), findsOneWidget);
        expect(find.text('12 special discount seats'), findsOneWidget);
        await tester.ensureVisible(find.text('Select seats'));
        expect(tester.takeException(), isNull);
      },
    );
  }

  testWidgets(
    'first bookable map is ready after the passenger reads results for four seconds',
    (tester) async {
      final query = SearchQuery(
        origin: _origin,
        destination: _destination,
        date: DateTime(2099, 10, 30),
      );
      final soldOut = _schedule(id: 12, hour: 8, availableSeats: 0);
      final bookable = _schedule();
      final requests = _SeatRequests();
      final router = GoRouter(
        initialLocation: '/search/results',
        routes: [
          GoRoute(
            path: '/search/results',
            builder: (_, _) => ScheduleResultsScreen(query: query),
          ),
          GoRoute(
            path: '/search/seats',
            builder: (_, _) => const SeatSelectionScreen(),
          ),
        ],
      );
      addTearDown(router.dispose);
      await tester.pumpWidget(
        ProviderScope(
          overrides: [
            passengerSessionProvider.overrideWithValue((
              passengerId: 4,
              generation: 1,
            )),
            travelRepositoryProvider.overrideWithValue(requests),
            schedulesProvider(
              query,
            ).overrideWith((_) async => [soldOut, bookable]),
          ],
          child: MaterialApp.router(
            theme: AppTheme.light,
            routerConfig: router,
          ),
        ),
      );
      await tester.pumpAndSettle();
      expect(requests.requestedSchedules, [bookable]);
      await tester.pump(const Duration(milliseconds: 1500));
      requests.responses.single.complete(
        const SeatLayoutResult(
          seats: [
            TravelSeat(
              number: '18',
              row: 0,
              column: 0,
              status: SeatAvailability.available,
              price: 2000,
              classId: 1,
            ),
          ],
          maximumSelectable: 1,
        ),
      );
      await tester.pump(const Duration(milliseconds: 2500));
      final selectSeats = find.descendant(
        of: find.byKey(ValueKey(bookable.scheduleDetailId)),
        matching: find.text('Select seats'),
      );
      await tester.scrollUntilVisible(
        selectSeats,
        240,
        scrollable: find.byType(Scrollable).first,
      );
      await tester.pumpAndSettle();
      await tester.tap(selectSeats);
      await tester.pump();
      await tester.pump(const Duration(milliseconds: 16));
      expect(find.text('18'), findsOneWidget);
      expect(requests.requestedSchedules, [bookable]);
      await tester.pumpAndSettle();
      await tester.tap(find.text('18'));
      await tester.pumpAndSettle();
      expect(find.text('1 seat selected'), findsOneWidget);
    },
  );

  testWidgets('only a fresh matching seat request can be handed off once', (
    tester,
  ) async {
    final query = SearchQuery(
      origin: _origin,
      destination: _destination,
      date: DateTime(2099),
    );
    final early = _schedule();
    final late = _schedule(id: 2, hour: 14);
    final requests = _SeatRequests();
    final loader = SeatLayoutLoader(requests, query);
    addTearDown(loader.discard);

    loader.prepare(early);
    loader.prepare(early);
    final pending = loader.open(early);
    const layout = SeatLayoutResult(seats: [], maximumSelectable: 0);
    requests.responses.single.complete(layout);
    expect(await pending, same(layout));
    loader.open(early);
    expect(requests.requestedSchedules, [early, early]);

    loader.prepare(early);
    final wrongTrip = requests.tokens.last!;
    loader.open(late);
    expect(wrongTrip.isCancelled, isTrue);
    expect(requests.requestedSchedules.last, same(late));

    loader.prepare(early);
    final expired = requests.tokens.last!;
    await tester.pump(const Duration(seconds: 8));
    requests.responses.last.complete(layout);
    await tester.pump(const Duration(seconds: 2));
    final count = requests.requestedSchedules.length;
    loader.prepare(early);
    expect(requests.requestedSchedules, hasLength(count));
    loader.open(early);
    expect(expired.isCancelled, isTrue);
    expect(requests.requestedSchedules, hasLength(count + 1));

    loader.prepare(early);
    requests.responses.last.completeError(StateError('offline'));
    await tester.pump();
    final failedCount = requests.requestedSchedules.length;
    loader.open(early);
    expect(requests.requestedSchedules, hasLength(failedCount + 1));
  });

  test('a new login cannot reuse the previous session’s pending map', () async {
    final query = SearchQuery(
      origin: _origin,
      destination: _destination,
      date: DateTime(2099, 10, 30),
    );
    final schedule = _schedule();
    final requests = _SeatRequests();
    final provider = seatLayoutLoaderProvider(query);
    final container = ProviderContainer(
      overrides: [
        travelRepositoryProvider.overrideWithValue(requests),
        passengerSessionProvider.overrideWithValue((
          passengerId: 4,
          generation: 1,
        )),
      ],
    );
    addTearDown(container.dispose);
    container.listen(provider, (_, _) {});
    container.read(provider).prepare(schedule);
    final firstToken = requests.tokens.single!;
    container.updateOverrides([
      travelRepositoryProvider.overrideWithValue(requests),
      passengerSessionProvider.overrideWithValue((
        passengerId: 4,
        generation: 2,
      )),
    ]);
    await container.pump();
    expect(firstToken.isCancelled, isTrue);
    container.read(provider).open(schedule);
    expect(requests.requestedSchedules, [schedule, schedule]);
  });

  testWidgets('sorting and selection preserve the selected schedule', (
    tester,
  ) async {
    final query = SearchQuery(
      origin: _origin,
      destination: _destination,
      date: DateTime(2099, 10, 30),
    );
    final early = _schedule();
    final cheap = _schedule(id: 2, hour: 14, amount: 8500, original: 8500);
    final container = ProviderContainer(
      overrides: [
        schedulesProvider(query).overrideWith((ref) async => [early, cheap]),
      ],
    );
    addTearDown(container.dispose);
    final router = GoRouter(
      initialLocation: '/search/results',
      routes: [
        GoRoute(
          path: '/search/results',
          builder: (_, _) => ScheduleResultsScreen(query: query),
        ),
        GoRoute(
          path: '/search/seats',
          builder: (_, _) => const Scaffold(body: Text('Seat selection')),
        ),
      ],
    );
    addTearDown(router.dispose);
    await tester.pumpWidget(
      UncontrolledProviderScope(
        container: container,
        child: MaterialApp.router(theme: AppTheme.light, routerConfig: router),
      ),
    );
    await tester.pumpAndSettle();
    expect(
      tester
          .widgetList<ScheduleResultCard>(find.byType(ScheduleResultCard))
          .first
          .schedule,
      same(early),
    );
    await tester.tap(find.text('Cheapest'));
    await tester.pumpAndSettle();
    expect(
      tester
          .widgetList<ScheduleResultCard>(find.byType(ScheduleResultCard))
          .first
          .schedule,
      same(cheap),
    );
    await tester.tap(find.text('Select seats').first);
    await tester.pumpAndSettle();
    expect(container.read(bookingFlowProvider).schedule, same(cheap));
    expect(find.text('Seat selection'), findsOneWidget);
    expect(tester.takeException(), isNull);
  });
}
