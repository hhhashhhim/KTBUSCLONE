import 'package:flutter_riverpod/flutter_riverpod.dart';

import '../../startup/application/startup_controller.dart';

/// Calendar-only values: never convert the server's day to the device timezone.
class TravelCalendar {
  TravelCalendar.fromServerDate(
    String? value, {
    String? serverTime,
    Stopwatch? requestAge,
  }) : today = _parse(value),
       _requestAge = requestAge,
       _untilMidnight = _remainingDay(value, serverTime);

  final DateTime today;
  final Stopwatch? _requestAge;
  final Duration _untilMidnight;

  bool get isRecentlyVerified {
    final age = _requestAge?.elapsed;
    return age != null &&
        age < const Duration(minutes: 1) &&
        age < _untilMidnight;
  }

  static Duration _remainingDay(String? date, String? timestamp) {
    if (timestamp == null || !timestamp.startsWith('${date}T')) {
      return Duration.zero;
    }
    final zone = RegExp(r'(Z|[+-]\d\d:\d\d)$').firstMatch(timestamp)?.group(0);
    if (zone == null) return Duration.zero;
    final time = DateTime.tryParse(timestamp);
    final end = DateTime.tryParse('${date}T23:59:59$zone');
    if (time == null || end == null) return Duration.zero;
    // The server clock is precise to the second. Expire before its final second.
    return end.difference(time);
  }

  DateTime get lastDate => DateTime(today.year, today.month, today.day + 90);

  DateTime selection(DateTime? selected) {
    if (selected == null || selected.isBefore(today)) return today;
    if (selected.isAfter(lastDate)) return lastDate;
    return selected;
  }

  static DateTime _parse(String? value) {
    if (value == null || !RegExp(r'^\d{4}-\d{2}-\d{2}$').hasMatch(value)) {
      throw const FormatException('Travel date is unavailable. Please retry.');
    }
    final parts = value.split('-').map(int.parse).toList();
    final date = DateTime(parts[0], parts[1], parts[2]);
    if (parts[0] < 1 ||
        date.year != parts[0] ||
        date.month != parts[1] ||
        date.day != parts[2]) {
      throw const FormatException('Travel date is unavailable. Please retry.');
    }
    return date;
  }
}

final travelCalendarProvider = FutureProvider.autoDispose<TravelCalendar>((
  ref,
) async {
  // Include the whole round trip so even a delayed response cannot extend the day.
  final age = Stopwatch()..start();
  final config = await ref.watch(appConfigRepositoryProvider).fetch();
  return TravelCalendar.fromServerDate(
    config.serverDate,
    serverTime: config.serverTime,
    requestAge: age,
  );
}, retry: (retryCount, error) => null);
