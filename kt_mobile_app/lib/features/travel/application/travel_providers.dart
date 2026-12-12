import 'dart:async';

import 'package:dio/dio.dart';
import 'package:flutter/painting.dart';
import 'package:flutter_riverpod/flutter_riverpod.dart';

import '../../../core/providers.dart';
import '../../auth/application/auth_controller.dart';
import '../data/last_origin_preferences.dart';
import '../data/travel_repository.dart';
import '../domain/travel_models.dart';

final travelRepositoryProvider = Provider<TravelRepository>(
  (ref) => TravelRepository(ref.watch(apiClientProvider)),
);

// Origin IDs key destination lists. The null key holds departure cities.
class CityCatalogCache {
  CityCatalogCache(this._repository);

  final TravelRepository _repository;
  final _lists = <int?, List<CityOption>>{};
  final _pending = <int?, Future<List<CityOption>>>{};

  Map<int, List<CityOption>>? _includedDestinations;

  List<CityOption>? cached(int? originId) {
    final included = _includedDestinations;
    if (originId != null && included != null) {
      return included[originId] ?? const [];
    }
    return _lists[originId];
  }

  bool contains(int? originId, CityOption? selection) =>
      selection != null &&
      (cached(originId)?.any((city) => city.id == selection.id) ?? false);

  Future<List<CityOption>> refresh(int? originId) {
    if (originId != null && _includedDestinations != null) {
      return Future.value(_includedDestinations![originId] ?? const []);
    }
    return _pending.putIfAbsent(
      originId,
      () => _load(originId).whenComplete(() {
        _pending.remove(originId);
      }),
    );
  }

  Future<List<CityOption>> _load(int? originId) async {
    final cities = originId == null
        ? await _repository.cities()
        : await _repository.destinations(originId);
    if (originId == null) {
      // Replace the whole snapshot, so a withdrawn pair disappears on refresh.
      _includedDestinations = cities.every((city) => city.destinations != null)
          ? {for (final city in cities) city.id: city.destinations!}
          : null;
    }
    return _lists[originId] = List.unmodifiable(cities);
  }
}

final cityCatalogCacheProvider = Provider<CityCatalogCache>((ref) {
  ref.watch(passengerSessionProvider);
  return CityCatalogCache(ref.watch(travelRepositoryProvider));
});

final lastOriginPreferencesProvider = Provider(
  (ref) => LastOriginPreferences(),
);

final lastOriginProvider = NotifierProvider<LastOriginController, int?>(
  LastOriginController.new,
);

class LastOriginController extends Notifier<int?> {
  int _revision = 0;

  @override
  int? build() {
    final passenger = ref.watch(passengerSessionProvider).passengerId;
    final revision = ++_revision;
    final sessionRef = ref;
    if (passenger != null) {
      ref.watch(lastOriginPreferencesProvider).read(passenger).then((id) {
        if (sessionRef.mounted && revision == _revision && id != null) {
          state = id;
        }
      });
    }
    return null;
  }

  Future<void> select(int originId) async {
    final passenger = ref.read(passengerSessionProvider).passengerId;
    if (passenger == null) return;
    ++_revision;
    state = originId;
    await ref.read(lastOriginPreferencesProvider).write(passenger, originId);
  }
}

// On older servers the catalog has no destination lists. Preload the saved
// origin separately only when that fallback is needed.
final prefetchLastDestinationsProvider = FutureProvider<void>((ref) async {
  final cache = ref.watch(cityCatalogCacheProvider);
  final originId = ref.watch(lastOriginProvider);
  if (originId == null) return;
  await ref.watch(prefetchCitiesProvider.future);
  if (ref.mounted && cache.cached(originId) == null) {
    await cache.refresh(originId);
  }
}, retry: (_, _) => null);

// Warm the cache once on signed-in Home. Each Search visit revalidates it.
final prefetchCitiesProvider = FutureProvider<List<CityOption>>((ref) {
  final cache = ref.watch(cityCatalogCacheProvider);
  if (ref.watch(passengerSessionProvider).passengerId == null) return const [];
  return cache.refresh(null);
}, retry: (_, _) => null);

final citiesProvider = FutureProvider.autoDispose<List<CityOption>>(
  (ref) => ref.watch(cityCatalogCacheProvider).refresh(null),
  retry: (_, _) => null,
);

// Key private caches by login session. Separate provider instances also prevent
// AsyncValue's previous-data loading/error state from exposing another account.
final savedPassengersProvider = FutureProvider.autoDispose
    .family<List<SavedPassenger>, PassengerSession>((ref, session) {
      if (!_isCurrentSession(ref, session)) return const [];
      return ref.watch(travelRepositoryProvider).savedPassengers();
    });

NetworkImage fleetNetworkImage(String url) =>
    NetworkImage(url, headers: const {'Cache-Control': 'no-cache'});

final fleetGalleryProvider = FutureProvider<List<FleetMedia>>((ref) async {
  final passengerId = ref.watch(
    authControllerProvider.select((state) => state.passenger?.id),
  );
  if (passengerId == null) return const [];

  final items = await ref.watch(travelRepositoryProvider).fleet();
  if (!ref.mounted) return const [];
  // A published URL can keep its name while its image bytes change. Evict
  // only catalog images so a successful refresh also reloads their pixels.
  await Future.wait(
    items
        .map((item) => item.imageUrl)
        .where((url) => url.isNotEmpty)
        .toSet()
        .map((url) => fleetNetworkImage(url).evict()),
  );
  return items;
}, retry: (_, _) => null);

final loyaltyWalletProvider = FutureProvider.autoDispose
    .family<LoyaltyWallet, PassengerSession>((ref, session) {
      if (!_isCurrentSession(ref, session)) {
        return const LoyaltyWallet(active: false, pointsAvailable: 0);
      }
      return ref.watch(travelRepositoryProvider).wallet();
    });

final destinationsProvider = FutureProvider.autoDispose
    .family<List<CityOption>, int>(
      (ref, originId) => ref.watch(cityCatalogCacheProvider).refresh(originId),
      retry: (_, _) => null,
    );

final schedulesProvider = FutureProvider.autoDispose
    .family<List<TravelSchedule>, SearchQuery>(
      (ref, query) {
        ref.watch(passengerSessionProvider);
        final token = CancelToken();
        ref.onDispose(token.cancel);
        return ref
            .watch(travelRepositoryProvider)
            .schedules(query, cancelToken: token);
      },
      // Show search failures immediately; the screen offers an explicit retry.
      retry: (retryCount, error) => null,
    );

final seatLayoutLoaderProvider = Provider.autoDispose
    .family<SeatLayoutLoader, SearchQuery>((ref, query) {
      ref.watch(passengerSessionProvider);
      final loader = SeatLayoutLoader(
        ref.watch(travelRepositoryProvider),
        query,
      );
      ref.onDispose(loader.discard);
      return loader;
    });

class SeatLayoutLoader {
  SeatLayoutLoader(this._repository, this._query);

  static const _maximumAge = Duration(seconds: 10);
  final TravelRepository _repository;
  final SearchQuery _query;
  final _age = Stopwatch();
  TravelSchedule? _candidate;
  Future<SeatLayoutResult>? _request;
  CancelToken? _cancelToken;
  Timer? _expiry;

  void prepare(TravelSchedule schedule) {
    if (identical(schedule, _candidate)) return;
    discard();
    _candidate = schedule;
    final token = _cancelToken = CancelToken();
    _age
      ..reset()
      ..start();
    final request = _request = Future.sync(
      () => _repository.seats(schedule, _query, cancelToken: token),
    );
    _expiry = Timer(_maximumAge, discard);
    request.then<void>(
      (_) {},
      onError: (Object error, StackTrace stack) {
        if (identical(_request, request)) discard();
      },
    );
  }

  Future<SeatLayoutResult> open(TravelSchedule schedule) {
    final request =
        identical(schedule, _candidate) && _age.elapsed < _maximumAge
        ? _request
        : null;
    _candidate = null;
    // The seat screen now owns this request, including any remaining network wait.
    if (request != null) _cancelToken = null;
    discard();
    return request ?? _repository.seats(schedule, _query);
  }

  void discard() {
    _expiry?.cancel();
    _cancelToken?.cancel();
    _cancelToken = null;
    _request = null;
    // Keep the candidate so an unrelated rebuild cannot start a polling loop.
  }
}

final bookingsProvider = FutureProvider.autoDispose
    .family<List<BookingSummary>, PassengerSession>(
      (ref, session) {
        if (!_isCurrentSession(ref, session)) return const [];
        final cancelToken = CancelToken();
        ref.onDispose(cancelToken.cancel);
        return ref
            .watch(travelRepositoryProvider)
            .bookings(cancelToken: cancelToken);
      },
      // Surface failures immediately so My Trips can offer an explicit retry.
      retry: (retryCount, error) => null,
    );

bool _isCurrentSession(Ref ref, PassengerSession session) {
  final current = ref.watch(passengerSessionProvider);
  return session.passengerId != null && current == session;
}

class BookingFlowState {
  const BookingFlowState({
    this.query,
    this.schedule,
    this.availableSeats = const [],
    this.selectedSeats = const [],
    this.passengers = const [],
    this.quote,
  });

  final SearchQuery? query;
  final TravelSchedule? schedule;
  final List<TravelSeat> availableSeats;
  final List<TravelSeat> selectedSeats;
  final List<PassengerDetails> passengers;
  final FareQuote? quote;

  BookingFlowState copyWith({
    SearchQuery? query,
    TravelSchedule? schedule,
    List<TravelSeat>? availableSeats,
    List<TravelSeat>? selectedSeats,
    List<PassengerDetails>? passengers,
    FareQuote? quote,
    bool clearQuote = false,
  }) => BookingFlowState(
    query: query ?? this.query,
    schedule: schedule ?? this.schedule,
    availableSeats: availableSeats ?? this.availableSeats,
    selectedSeats: selectedSeats ?? this.selectedSeats,
    passengers: passengers ?? this.passengers,
    quote: clearQuote ? null : quote ?? this.quote,
  );
}

final bookingFlowProvider =
    NotifierProvider<BookingFlowController, BookingFlowState>(
      BookingFlowController.new,
    );

class BookingFlowController extends Notifier<BookingFlowState> {
  @override
  BookingFlowState build() {
    ref.watch(passengerSessionProvider);
    return const BookingFlowState();
  }

  void begin(SearchQuery query, TravelSchedule schedule) {
    state = BookingFlowState(query: query, schedule: schedule);
  }

  void setSeatLayout(List<TravelSeat> seats) {
    state = state.copyWith(availableSeats: seats);
  }

  bool toggleSeat(TravelSeat seat, int maximumSelectable) {
    final selected = [...state.selectedSeats];
    final index = selected.indexWhere((item) => item.number == seat.number);
    if (index >= 0) {
      selected.removeAt(index);
    } else {
      if (!seat.selectable || selected.length >= maximumSelectable) {
        return false;
      }
      selected.add(seat);
    }
    state = state.copyWith(
      selectedSeats: selected,
      passengers: const [],
      clearQuote: true,
    );
    return true;
  }

  void setPassengers(List<PassengerDetails> passengers) {
    state = state.copyWith(passengers: passengers, clearQuote: true);
  }

  void setQuote(FareQuote quote) {
    state = state.copyWith(quote: quote);
  }

  void reset() => state = const BookingFlowState();
}
