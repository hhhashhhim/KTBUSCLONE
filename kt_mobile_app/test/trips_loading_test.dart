import 'dart:async';

import 'package:dio/dio.dart';
import 'package:flutter/material.dart';
import 'package:flutter_riverpod/flutter_riverpod.dart';
import 'package:flutter_test/flutter_test.dart';
import 'package:kt_mobile_app/core/network/api_exception.dart';
import 'package:kt_mobile_app/features/auth/application/auth_controller.dart';
import 'package:kt_mobile_app/features/tickets/tickets_screen.dart';
import 'package:kt_mobile_app/features/travel/application/travel_providers.dart';
import 'package:kt_mobile_app/features/travel/domain/travel_models.dart';

import 'payment_test.dart' show booking, FakeTravelRepository;

class TripsRepository extends FakeTravelRepository {
  TripsRepository() : super(booking());

  Object? failure;
  Completer<List<BookingSummary>>? pending;

  @override
  Future<List<BookingSummary>> bookings({CancelToken? cancelToken}) async {
    listReads++;
    if (failure != null) throw failure!;
    return pending == null ? [result] : pending!.future;
  }
}

Future<void> pumpTrips(WidgetTester tester, TripsRepository repository) async {
  await tester.pumpWidget(
    ProviderScope(
      overrides: [
        passengerSessionProvider.overrideWithValue((
          passengerId: 1,
          generation: 0,
        )),
        travelRepositoryProvider.overrideWithValue(repository),
      ],
      child: MaterialApp(home: TicketsScreen(now: tester.binding.clock.now)),
    ),
  );
  await tester.pump();
  await tester.pump(const Duration(milliseconds: 50));
}

void main() {
  BookingSummary trip(
    String reference,
    DateTime departure,
    String status, {
    String? paymentStatus,
    String? nestedStatus,
    DateTime? expiry,
  }) => BookingSummary.fromJson({
    'id': 42,
    'reference': reference,
    'status': status,
    'payment_status': paymentStatus ?? status,
    'departure_at': departure.toIso8601String(),
    if (expiry != null)
      'payment': {
        'id': 'p',
        'method': 'bank_alfalah',
        'status': nestedStatus ?? paymentStatus ?? status,
        'expires_at': expiry.toUtc().toIso8601String(),
      },
  });

  void expectCount(String label, int count) {
    expect(
      find.descendant(
        of: find.widgetWithText(InkWell, label),
        matching: find.text('$count'),
      ),
      findsOneWidget,
    );
  }

  testWidgets(
    'My Trips groups by booking and payment status before departure time',
    (tester) async {
      final now = tester.binding.clock.now();
      final future = now.add(const Duration(days: 1));
      final old = now.subtract(const Duration(days: 2));
      final recent = now.subtract(const Duration(minutes: 12));
      final trips = [
        trip(
          'Next paid ticket',
          future,
          'confirmed',
          paymentStatus: 'paid',
          expiry: old,
        ),
        trip(
          'Completed journey',
          old,
          'confirmed',
          paymentStatus: 'paid',
          expiry: old,
        ),
        trip('Recently expired', future, 'expired', expiry: recent),
        trip(
          'Expired payment',
          future,
          'pending',
          nestedStatus: 'expired',
          expiry: old,
        ),
        trip(
          'Top-level expiry',
          future,
          'pending',
          paymentStatus: 'expired',
          nestedStatus: 'pending',
          expiry: old,
        ),
        trip('Cancelled booking', future, 'Canceled', expiry: old),
        trip(
          'Cancelled payment',
          future,
          'pending',
          nestedStatus: 'CANCELLED',
          expiry: recent,
        ),
        trip('Legacy expired', old, 'expired'),
      ];
      final repo = TripsRepository()
        ..pending = (Completer<List<BookingSummary>>()..complete(trips));
      addTearDown(() => tester.pumpWidget(const SizedBox()));
      await pumpTrips(tester, repo);
      expectCount('Upcoming', 1);
      expectCount('Past', 2);
      expectCount('Cancelled', 2);
      expect(find.text('Next paid ticket'), findsOneWidget);
      await tester.tap(find.text('Past'));
      await tester.pumpAndSettle();
      expect(find.text('Completed journey'), findsOneWidget);
      expect(find.text('Recently expired'), findsOneWidget);
      await tester.tap(find.text('Cancelled'));
      await tester.pumpAndSettle();
      expect(find.text('Cancelled booking'), findsOneWidget);
      expect(find.text('Cancelled payment'), findsOneWidget);
    },
  );

  testWidgets(
    'an expired ticket leaves Past exactly one hour after payment expiry',
    (tester) async {
      final now = tester.binding.clock.now();
      final repo = TripsRepository()
        ..result = trip(
          'Expired hold',
          now.add(const Duration(days: 1)),
          'expired',
          expiry: now.subtract(const Duration(minutes: 59)),
        );
      addTearDown(() => tester.pumpWidget(const SizedBox()));
      await pumpTrips(tester, repo);
      expectCount('Upcoming', 0);
      await tester.tap(find.text('Past'));
      await tester.pump();
      final cutoff = now.add(const Duration(minutes: 1));
      await tester.pump(
        cutoff.difference(tester.binding.clock.now()) -
            const Duration(milliseconds: 1),
      );
      expect(find.text('Expired hold'), findsOneWidget);
      await tester.pump(const Duration(milliseconds: 1));
      expect(find.text('Expired hold'), findsNothing);
      expect(find.text('No past trips'), findsOneWidget);
      expectCount('Past', 0);
    },
  );

  testWidgets(
    'an unpaid deadline leaves Upcoming and a paid refresh restores the ticket',
    (tester) async {
      final now = tester.binding.clock.now();
      final departure = now.add(const Duration(days: 1));
      final expiry = now.add(const Duration(seconds: 5));
      final repo = TripsRepository()
        ..result = trip(
          'Payment in progress',
          departure,
          'pending',
          expiry: expiry,
        );
      addTearDown(() => tester.pumpWidget(const SizedBox()));
      await pumpTrips(tester, repo);
      expectCount('Upcoming', 1);
      await tester.pump(const Duration(seconds: 5));
      await tester.pumpAndSettle();
      expectCount('Upcoming', 0);
      expectCount('Past', 1);
      repo.result = trip(
        'Confirmed ticket',
        departure,
        'confirmed',
        paymentStatus: 'paid',
        expiry: expiry,
      );
      await tester.pump(const Duration(hours: 1));
      await tester.pumpAndSettle();
      expectCount('Past', 0);
      expect(find.text('Confirmed ticket'), findsOneWidget);
    },
  );

  for (final error in [
    const ApiException('The server took too long to respond.'),
    const ApiException('The booking was not found.', statusCode: 404),
  ]) {
    testWidgets('trip failure shows retry immediately: $error', (tester) async {
      final repository = TripsRepository()..failure = error;
      addTearDown(() => tester.pumpWidget(const SizedBox()));
      await pumpTrips(tester, repository);

      expect(find.text('Could not load trips'), findsOneWidget);
      expect(find.text(error.message), findsOneWidget);
      expect(find.text('Loading your trips…'), findsNothing);

      final failedReads = repository.listReads;
      await tester.pump(const Duration(seconds: 30));
      expect(repository.listReads, failedReads);

      repository.failure = null;
      await tester.tap(find.text('Try again'));
      await tester.pumpAndSettle();
      expect(repository.listReads, failedReads + 1);
      expect(find.text('KT-00000042'), findsOneWidget);
      expect(find.text('Could not load trips'), findsNothing);
    });
  }

  testWidgets('pending trips show loading then display the returned booking', (
    tester,
  ) async {
    final pending = Completer<List<BookingSummary>>();
    final repository = TripsRepository()..pending = pending;
    addTearDown(() => tester.pumpWidget(const SizedBox()));
    await pumpTrips(tester, repository);
    expect(find.text('Loading your trips…'), findsOneWidget);

    pending.complete([booking()]);
    await tester.pumpAndSettle();
    expect(find.text('Loading your trips…'), findsNothing);
    expect(find.text('KT-00000042'), findsOneWidget);
  });
}
