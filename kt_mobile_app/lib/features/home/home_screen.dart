import 'package:flutter/material.dart';
import 'package:flutter_riverpod/flutter_riverpod.dart';
import 'package:go_router/go_router.dart';
import 'package:intl/intl.dart';

import '../../core/theme/app_colors.dart';
import '../../core/theme/app_gradients.dart';
import '../../core/theme/app_radius.dart';
import '../auth/application/auth_controller.dart';
import '../startup/application/startup_controller.dart';
import '../travel/application/travel_providers.dart';
import '../travel/domain/travel_models.dart';
import 'adaptive_home_content.dart';
import 'fleet_photos.dart';
import 'app_media_strip.dart';

final homeClockProvider = StreamProvider.autoDispose<DateTime>((ref) async* {
  yield DateTime.now();
  yield* Stream.periodic(const Duration(minutes: 1), (_) => DateTime.now());
});

class HomeScreen extends ConsumerWidget {
  const HomeScreen({super.key});

  @override
  Widget build(BuildContext context, WidgetRef ref) {
    final passenger = ref.watch(authControllerProvider).passenger;
    String? rememberedCity;
    if (passenger?.mobileVerified == true) {
      ref.watch(prefetchCitiesProvider);
      ref.watch(prefetchLastDestinationsProvider);
      final originId = ref.watch(lastOriginProvider);
      rememberedCity = ref
          .watch(cityCatalogCacheProvider)
          .cached(null)
          ?.where((city) => city.id == originId)
          .firstOrNull
          ?.name;
    }
    final bookings = ref.watch(
      bookingsProvider(ref.watch(passengerSessionProvider)),
    );
    final config = ref.watch(mobileAppConfigProvider);
    final now = ref.watch(homeClockProvider).value ?? DateTime.now();
    BookingSummary? upcoming;
    for (final booking in bookings.asData?.value ?? const <BookingSummary>[]) {
      if (booking.status != 'confirmed' || !booking.departureAt.isAfter(now)) {
        continue;
      }
      if (upcoming == null ||
          booking.departureAt.isBefore(upcoming.departureAt)) {
        upcoming = booking;
      }
    }
    final nextTrip = upcoming;
    final keepNextTripVisible =
        nextTrip != null &&
        nextTrip.departureAt.difference(now) <= const Duration(hours: 24);
    return Scaffold(
      body: SafeArea(
        child: RefreshIndicator(
          onRefresh: () async {
            Object? mediaError;
            // A trips failure must not prevent new ERP images from loading.
            await Future.wait([
              ref
                  .refresh(
                    bookingsProvider(ref.read(passengerSessionProvider)).future,
                  )
                  .then<void>((_) {}, onError: (Object _, StackTrace __) {}),
              ref
                  .refresh(fleetGalleryProvider.future)
                  .then<void>(
                    (_) {},
                    onError: (Object error, StackTrace _) {
                      mediaError = error;
                    },
                  ),
            ]);
            if (mediaError != null && context.mounted) {
              ScaffoldMessenger.of(context).showSnackBar(
                const SnackBar(
                  content: Text(
                    'Could not refresh app images. Pull down to try again.',
                  ),
                ),
              );
            }
          },
          child: AdaptiveHomeContent(
            keepNextTripVisible: keepNextTripVisible,
            header: Column(
              children: [
                Row(
                  children: [
                    Image.asset(
                      'assets/images/kainat-header-logo.png',
                      width: 100,
                      height: 56,
                      fit: BoxFit.contain,
                      alignment: Alignment.centerLeft,
                      semanticLabel: 'Kainat Travels',
                    ),
                    const SizedBox(width: 10),
                    Expanded(
                      child: Container(
                        height: 48,
                        padding: const EdgeInsets.fromLTRB(5, 4, 12, 4),
                        decoration: const BoxDecoration(
                          gradient: AppGradients.primary,
                          borderRadius: AppRadius.button,
                          border: Border.fromBorderSide(
                            BorderSide(color: Color(0x66FFFFFF)),
                          ),
                          boxShadow: _HomeCard.compactShadows,
                        ),
                        child: Row(
                          children: [
                            CircleAvatar(
                              radius: 19,
                              backgroundColor: Colors.white.withValues(
                                alpha: .2,
                              ),
                              child: Text(
                                (passenger?.fullName ?? 'T').characters.first
                                    .toUpperCase(),
                                style: const TextStyle(
                                  color: Colors.white,
                                  fontWeight: FontWeight.w800,
                                ),
                              ),
                            ),
                            const SizedBox(width: 8),
                            Expanded(
                              child: Column(
                                mainAxisAlignment: MainAxisAlignment.center,
                                crossAxisAlignment: CrossAxisAlignment.start,
                                children: [
                                  const Text(
                                    'ASSALAM-O-ALAIKUM',
                                    style: TextStyle(
                                      color: Colors.white70,
                                      fontSize: 8.5,
                                      letterSpacing: .5,
                                    ),
                                  ),
                                  Text(
                                    passenger?.fullName ?? 'Traveller',
                                    maxLines: 1,
                                    overflow: TextOverflow.ellipsis,
                                    style: const TextStyle(
                                      color: Colors.white,
                                      fontSize: 13,
                                      height: 1.25,
                                      fontWeight: FontWeight.w800,
                                    ),
                                  ),
                                ],
                              ),
                            ),
                          ],
                        ),
                      ),
                    ),
                    if (config?.features.notifications == true) ...[
                      const SizedBox(width: 9),
                      Stack(
                        children: [
                          Material(
                            color: AppColors.surfaceAlt,
                            elevation: 4,
                            shadowColor: const Color(0x4020442E),
                            shape: const CircleBorder(),
                            child: IconButton(
                              onPressed: () => context.go('/notifications'),
                              icon: const Icon(
                                Icons.notifications_none_rounded,
                              ),
                            ),
                          ),
                          const Positioned(
                            right: 10,
                            top: 8,
                            child: CircleAvatar(
                              radius: 3.5,
                              backgroundColor: AppColors.gold,
                            ),
                          ),
                        ],
                      ),
                    ],
                  ],
                ),
                const SizedBox(height: 14),
              ],
            ),
            banner: const AppMediaStrip(
              placement: 'home_banner',
              showTitle: false,
            ),
            search: Column(
              children: [
                _HomeCard(
                  padding: const EdgeInsets.all(16),
                  onTap: () => context.go('/search'),
                  child: Column(
                    children: [
                      Row(
                        children: [
                          const Expanded(
                            child: Column(
                              crossAxisAlignment: CrossAxisAlignment.start,
                              children: [
                                Text(
                                  'Where to today?',
                                  style: TextStyle(
                                    fontSize: 16,
                                    fontWeight: FontWeight.w800,
                                  ),
                                ),
                                SizedBox(height: 2),
                                Text(
                                  'Search buses across Pakistan',
                                  style: TextStyle(
                                    color: AppColors.muted,
                                    fontSize: 11.5,
                                  ),
                                ),
                              ],
                            ),
                          ),
                          Container(
                            width: 44,
                            height: 44,
                            decoration: const BoxDecoration(
                              color: AppColors.primary,
                              shape: BoxShape.circle,
                              border: Border.fromBorderSide(
                                BorderSide(color: Color(0xFFA6DDB4)),
                              ),
                              boxShadow: [
                                BoxShadow(
                                  color: Color(0x3300551F),
                                  blurRadius: 9,
                                  offset: Offset(0, 4),
                                ),
                              ],
                            ),
                            child: const Icon(
                              Icons.search_rounded,
                              color: Colors.white,
                              size: 25,
                            ),
                          ),
                        ],
                      ),
                      const SizedBox(height: 13),
                      Row(
                        children: [
                          Expanded(
                            child: _RouteField(
                              label: 'FROM',
                              value: rememberedCity ?? 'Choose origin',
                            ),
                          ),
                          const SizedBox(width: 9),
                          const Expanded(
                            child: _RouteField(
                              label: 'TO',
                              value: 'Choose destination',
                            ),
                          ),
                        ],
                      ),
                    ],
                  ),
                ),
                const SizedBox(height: 16),
              ],
            ),
            nextTrip: bookings.when(
              loading: () => const Padding(
                padding: EdgeInsets.only(bottom: 16),
                child: _UpcomingSkeleton(),
              ),
              error: (error, _) => Padding(
                padding: const EdgeInsets.only(bottom: 16),
                child: _HomeCard(
                  child: _InlineLoadFailure(
                    message: error.toString(),
                    onRetry: () => ref.invalidate(bookingsProvider),
                  ),
                ),
              ),
              data: (_) => nextTrip == null
                  ? const SizedBox.shrink()
                  : Padding(
                      padding: const EdgeInsets.only(bottom: 16),
                      child: _UpcomingTicket(booking: nextTrip),
                    ),
            ),
            content: Column(
              crossAxisAlignment: CrossAxisAlignment.stretch,
              children: [
                Row(
                  children: [
                    Expanded(
                      child: _QuickAction(
                        icon: Icons.confirmation_number_outlined,
                        label: 'My trips',
                        onTap: () => context.go('/tickets'),
                      ),
                    ),
                    const SizedBox(width: 9),
                    Expanded(
                      child: _QuickAction(
                        icon: Icons.person_outline_rounded,
                        label: 'Account',
                        onTap: () => context.go('/profile'),
                      ),
                    ),
                    if (config?.features.notifications == true) ...[
                      const SizedBox(width: 9),
                      Expanded(
                        child: _QuickAction(
                          icon: Icons.notifications_none_rounded,
                          label: 'Alerts',
                          onTap: () => context.go('/notifications'),
                        ),
                      ),
                    ],
                    const SizedBox(width: 9),
                    Expanded(
                      child: _QuickAction(
                        icon: Icons.headset_mic_outlined,
                        label: 'Support',
                        onTap: () => context.go('/profile'),
                      ),
                    ),
                  ],
                ),
                const SizedBox(height: 18),
                const AppMediaStrip(
                  placement: 'home_promotion',
                  heading: 'Travel highlights',
                ),
                const _BusSeatGuideBanner(),
                const SizedBox(height: 16),
                const _FleetSection(),
              ],
            ),
          ),
        ),
      ),
    );
  }
}

/// Raised surfaces scoped to Home so other screens keep their own card styling.
class _HomeCard extends StatelessWidget {
  const _HomeCard({
    required this.child,
    this.padding = const EdgeInsets.all(16),
    this.onTap,
    this.gradient,
    this.compact = false,
  });

  // A short base edge gives the card thickness; the softer shadows lift it.
  static const shadows = [
    BoxShadow(
      color: Color(0xFFCBD9D0),
      blurRadius: 1,
      spreadRadius: -1,
      offset: Offset(0, 3),
    ),
    BoxShadow(
      color: Color(0x2920442E),
      blurRadius: 20,
      spreadRadius: -2,
      offset: Offset(0, 10),
    ),
    BoxShadow(color: Color(0x1F20442E), blurRadius: 5, offset: Offset(0, 3)),
  ];

  static const compactShadows = [
    BoxShadow(
      color: Color(0xFFC9D9CE),
      blurRadius: 1,
      spreadRadius: -1,
      offset: Offset(0, 3),
    ),
    BoxShadow(
      color: Color(0x2420442E),
      blurRadius: 12,
      spreadRadius: -2,
      offset: Offset(0, 6),
    ),
    BoxShadow(color: Color(0x1420442E), blurRadius: 3, offset: Offset(0, 2)),
  ];

  final Widget child;
  final EdgeInsetsGeometry padding;
  final VoidCallback? onTap;
  final Gradient? gradient;
  final bool compact;

  @override
  Widget build(BuildContext context) => DecoratedBox(
    decoration: BoxDecoration(
      gradient:
          gradient ??
          const LinearGradient(
            begin: Alignment.topLeft,
            end: Alignment.bottomRight,
            colors: [Colors.white, Color(0xFFF6FAF7)],
          ),
      borderRadius: AppRadius.card,
      border: Border.all(
        color: gradient == null ? Colors.white : const Color(0x66FFFFFF),
      ),
      boxShadow: compact ? compactShadows : shadows,
    ),
    child: Material(
      color: Colors.transparent,
      borderRadius: AppRadius.card,
      child: InkWell(
        onTap: onTap,
        borderRadius: AppRadius.card,
        child: Padding(padding: padding, child: child),
      ),
    ),
  );
}

class _RouteField extends StatelessWidget {
  const _RouteField({required this.label, required this.value});
  final String label;
  final String value;

  @override
  Widget build(BuildContext context) => Container(
    constraints: const BoxConstraints(minHeight: 62),
    padding: const EdgeInsets.symmetric(horizontal: 12, vertical: 10),
    decoration: const BoxDecoration(
      color: AppColors.surfaceAlt,
      borderRadius: AppRadius.field,
      border: Border.fromBorderSide(BorderSide(color: Colors.white)),
      boxShadow: [
        BoxShadow(
          color: Color(0x1420442E),
          blurRadius: 5,
          offset: Offset(0, 3),
        ),
      ],
    ),
    child: Column(
      mainAxisSize: MainAxisSize.min,
      crossAxisAlignment: CrossAxisAlignment.start,
      mainAxisAlignment: MainAxisAlignment.center,
      children: [
        Text(
          label,
          style: const TextStyle(
            fontSize: 9,
            letterSpacing: .4,
            color: AppColors.muted,
          ),
        ),
        const SizedBox(height: 3),
        Text(
          value,
          maxLines: 1,
          overflow: TextOverflow.ellipsis,
          style: const TextStyle(fontSize: 13, fontWeight: FontWeight.w700),
        ),
      ],
    ),
  );
}

class _UpcomingTicket extends StatelessWidget {
  const _UpcomingTicket({required this.booking});
  final BookingSummary booking;

  @override
  Widget build(BuildContext context) => InkWell(
    onTap: () => context.push('/tickets/${booking.id}'),
    borderRadius: AppRadius.card,
    child: Container(
      padding: const EdgeInsets.all(16),
      decoration: const BoxDecoration(
        gradient: AppGradients.ticket,
        borderRadius: AppRadius.card,
        border: Border.fromBorderSide(BorderSide(color: Color(0x66FFFFFF))),
        boxShadow: _HomeCard.shadows,
      ),
      child: Column(
        children: [
          Row(
            children: [
              Container(
                padding: const EdgeInsets.symmetric(
                  horizontal: 10,
                  vertical: 5,
                ),
                decoration: const BoxDecoration(
                  color: AppColors.gold,
                  borderRadius: AppRadius.button,
                ),
                child: const Text(
                  'NEXT TRIP',
                  style: TextStyle(fontSize: 9, fontWeight: FontWeight.w900),
                ),
              ),
              const SizedBox(width: 8),
              Expanded(
                child: Text(
                  booking.reference,
                  style: const TextStyle(
                    color: Colors.white70,
                    fontSize: 10,
                    letterSpacing: 1.2,
                  ),
                ),
              ),
              _StatusPill(booking.status),
            ],
          ),
          const SizedBox(height: 18),
          Row(
            children: [
              Expanded(
                child: _TicketStop(booking.originName, booking.departureAt),
              ),
              const Padding(
                padding: EdgeInsets.symmetric(horizontal: 10),
                child: Icon(
                  Icons.directions_bus_filled_rounded,
                  color: AppColors.gold,
                  size: 24,
                ),
              ),
              Expanded(
                child: _TicketStop(booking.destinationName, null, right: true),
              ),
            ],
          ),
          const SizedBox(height: 14),
          Divider(color: Colors.white.withValues(alpha: .22), height: 1),
          const SizedBox(height: 12),
          Row(
            children: [
              Text(
                'Seat ${booking.seats.join(', ')}',
                style: const TextStyle(color: Colors.white70, fontSize: 11),
              ),
              const Spacer(),
              Text(
                DateFormat('d MMM yyyy').format(booking.departureAt),
                style: const TextStyle(color: Colors.white70, fontSize: 11),
              ),
            ],
          ),
        ],
      ),
    ),
  );
}

class _TicketStop extends StatelessWidget {
  const _TicketStop(this.city, this.time, {this.right = false});
  final String city;
  final DateTime? time;
  final bool right;

  @override
  Widget build(BuildContext context) => Column(
    crossAxisAlignment: right
        ? CrossAxisAlignment.end
        : CrossAxisAlignment.start,
    children: [
      Text(
        city,
        maxLines: 1,
        overflow: TextOverflow.ellipsis,
        style: const TextStyle(
          color: Colors.white,
          fontSize: 18,
          height: 1.1,
          fontWeight: FontWeight.w800,
        ),
      ),
      if (time != null) ...[
        const SizedBox(height: 4),
        Text(
          DateFormat('h:mm a').format(time!),
          style: const TextStyle(color: Colors.white70, fontSize: 11),
        ),
      ],
    ],
  );
}

class _StatusPill extends StatelessWidget {
  const _StatusPill(this.status);
  final String status;

  @override
  Widget build(BuildContext context) => Container(
    padding: const EdgeInsets.symmetric(horizontal: 9, vertical: 5),
    decoration: BoxDecoration(
      color: Colors.white.withValues(alpha: .16),
      borderRadius: AppRadius.button,
    ),
    child: Text(
      status,
      style: const TextStyle(
        color: Colors.white,
        fontSize: 9.5,
        fontWeight: FontWeight.w700,
      ),
    ),
  );
}

class _QuickAction extends StatelessWidget {
  const _QuickAction({
    required this.icon,
    required this.label,
    required this.onTap,
  });
  final IconData icon;
  final String label;
  final VoidCallback onTap;

  @override
  Widget build(BuildContext context) => _HomeCard(
    compact: true,
    padding: EdgeInsets.zero,
    onTap: onTap,
    child: Container(
      constraints: const BoxConstraints(minHeight: 88),
      padding: const EdgeInsets.symmetric(horizontal: 6, vertical: 12),
      child: Column(
        mainAxisSize: MainAxisSize.min,
        children: [
          CircleAvatar(
            radius: 20,
            backgroundColor: AppColors.primarySoft,
            foregroundColor: AppColors.primary,
            child: Icon(icon, size: 21),
          ),
          const SizedBox(height: 7),
          Text(
            label,
            maxLines: 1,
            style: const TextStyle(fontSize: 10.5, fontWeight: FontWeight.w700),
          ),
        ],
      ),
    ),
  );
}

class _FleetCard extends StatelessWidget {
  const _FleetCard({required this.photo});
  final FleetPhoto photo;

  @override
  Widget build(BuildContext context) => Container(
    width: 222,
    margin: const EdgeInsets.only(right: 10),
    child: _HomeCard(
      padding: EdgeInsets.zero,
      onTap: () => context.push('/fleet'),
      child: ClipRRect(
        borderRadius: AppRadius.card,
        child: Stack(
          fit: StackFit.expand,
          children: [
            FleetPhotoImage(photo: photo),
            const DecoratedBox(
              decoration: BoxDecoration(
                gradient: LinearGradient(
                  begin: Alignment.topCenter,
                  end: Alignment.bottomCenter,
                  colors: [Colors.transparent, Color(0xB0000000)],
                  stops: [.55, 1],
                ),
              ),
            ),
            Positioned(
              left: 13,
              right: 13,
              bottom: 11,
              child: Text(
                photo.title,
                style: const TextStyle(
                  color: Colors.white,
                  fontSize: 12,
                  fontWeight: FontWeight.w700,
                ),
              ),
            ),
          ],
        ),
      ),
    ),
  );
}

class _FleetSection extends ConsumerStatefulWidget {
  const _FleetSection();

  @override
  ConsumerState<_FleetSection> createState() => _FleetSectionState();
}

class _FleetSectionState extends ConsumerState<_FleetSection> {
  static const _cardExtent = 232.0;

  final ScrollController _controller = ScrollController();

  @override
  void dispose() {
    _controller.dispose();
    super.dispose();
  }

  void _showNextImage() {
    if (!_controller.hasClients) return;

    final position = _controller.position;
    final nextOffset = position.pixels + _cardExtent;
    final target = nextOffset >= position.maxScrollExtent
        ? (position.pixels >= position.maxScrollExtent - 4
              ? position.minScrollExtent
              : position.maxScrollExtent)
        : nextOffset;

    _controller.animateTo(
      target,
      duration: const Duration(milliseconds: 350),
      curve: Curves.easeOutCubic,
    );
  }

  @override
  Widget build(BuildContext context) {
    final photos = ref.watch(appPhotosProvider('home_carousel'));
    return Column(
      children: [
        Align(
          alignment: Alignment.centerRight,
          child: TextButton.icon(
            onPressed: _showNextImage,
            icon: const Icon(Icons.swipe_rounded, size: 14),
            label: const Text('Swipe', style: TextStyle(fontSize: 11)),
          ),
        ),
        SizedBox(
          height: 176,
          child: Scrollbar(
            controller: _controller,
            child: ListView.builder(
              controller: _controller,
              primary: false,
              clipBehavior: Clip.none,
              padding: const EdgeInsets.only(top: 2, bottom: 16),
              scrollDirection: Axis.horizontal,
              physics: const BouncingScrollPhysics(
                parent: AlwaysScrollableScrollPhysics(),
              ),
              itemCount: photos.length,
              itemBuilder: (context, index) => _FleetCard(photo: photos[index]),
            ),
          ),
        ),
      ],
    );
  }
}

class _BusSeatGuideBanner extends StatelessWidget {
  const _BusSeatGuideBanner();

  @override
  Widget build(BuildContext context) => _HomeCard(
    padding: const EdgeInsets.all(15),
    gradient: AppGradients.ticket,
    onTap: () => context.push('/fleet'),
    child: SizedBox(
      width: double.infinity,
      child: Row(
        children: [
          Container(
            width: 48,
            height: 48,
            decoration: BoxDecoration(
              color: Colors.white.withValues(alpha: .16),
              shape: BoxShape.circle,
            ),
            child: const Icon(
              Icons.airline_seat_recline_extra_rounded,
              color: Colors.white,
              size: 27,
            ),
          ),
          const SizedBox(width: 13),
          const Expanded(
            child: Column(
              crossAxisAlignment: CrossAxisAlignment.start,
              children: [
                Text(
                  'Bus & seat guide',
                  style: TextStyle(
                    color: Colors.white,
                    fontWeight: FontWeight.w800,
                    fontSize: 15,
                  ),
                ),
                SizedBox(height: 3),
                Text(
                  'Explore bus types, interiors and seat information',
                  style: TextStyle(color: Colors.white70, fontSize: 11.5),
                ),
              ],
            ),
          ),
          const Icon(Icons.chevron_right_rounded, color: Colors.white),
        ],
      ),
    ),
  );
}

class _UpcomingSkeleton extends StatelessWidget {
  const _UpcomingSkeleton();

  @override
  Widget build(BuildContext context) => Container(
    height: 166,
    decoration: const BoxDecoration(
      color: AppColors.surfaceAlt,
      borderRadius: AppRadius.card,
      boxShadow: _HomeCard.shadows,
    ),
  );
}

class _InlineLoadFailure extends StatelessWidget {
  const _InlineLoadFailure({required this.message, required this.onRetry});
  final String message;
  final VoidCallback onRetry;

  @override
  Widget build(BuildContext context) => Row(
    children: [
      const Icon(Icons.cloud_off_outlined, color: AppColors.muted),
      const SizedBox(width: 10),
      Expanded(
        child: Text(message, maxLines: 2, overflow: TextOverflow.ellipsis),
      ),
      TextButton(onPressed: onRetry, child: const Text('Retry')),
    ],
  );
}
