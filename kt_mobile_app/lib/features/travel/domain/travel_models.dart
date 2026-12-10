import 'package:intl/intl.dart';
import '../../payments/domain/booking_payment.dart';

class CityOption {
  const CityOption({required this.id, required this.name, this.destinations});

  final int id;
  final String name;

  // Absent in flat city responses. An included empty list is authoritative.
  final List<CityOption>? destinations;

  factory CityOption.fromJson(Map<String, dynamic> json) => CityOption(
    id: (json['id'] as num).toInt(),
    name: json['name'].toString(),
    destinations: (json['destinations'] as List?)
        ?.map((item) => CityOption.fromJson(item as Map<String, dynamic>))
        .toList(growable: false),
  );
}

class SearchQuery {
  const SearchQuery({
    required this.origin,
    required this.destination,
    required this.date,
  });

  final CityOption origin;
  final CityOption destination;
  final DateTime date;

  Map<String, dynamic> get queryParameters => {
    'origin_id': origin.id,
    'destination_id': destination.id,
    'date': DateFormat('yyyy-MM-dd').format(date),
  };
}

class FareOption {
  const FareOption({
    required this.classId,
    required this.className,
    required this.amount,
    required this.originalAmount,
  });

  final int classId;
  final String className;
  final double amount;
  final double originalAmount;

  factory FareOption.fromJson(Map<String, dynamic> json) => FareOption(
    classId: (json['class_id'] as num).toInt(),
    className: (json['class_name'] ?? 'Standard').toString(),
    amount: (json['amount'] as num).toDouble(),
    originalAmount: ((json['original_amount'] ?? json['amount']) as num)
        .toDouble(),
  );
}

class TravelSchedule {
  const TravelSchedule({
    required this.id,
    required this.scheduleDetailId,
    required this.origin,
    required this.destination,
    required this.departureAt,
    required this.busClassName,
    required this.availableSeats,
    required this.totalSeats,
    required this.fares,
    this.arrivalAt,
    this.availableSpecialSeats = 0,
  });

  final int id;
  final int scheduleDetailId;
  final CityOption origin;
  final CityOption destination;
  final DateTime departureAt;
  final DateTime? arrivalAt;
  final String busClassName;
  final int availableSeats;
  final int availableSpecialSeats;
  final int totalSeats;
  final List<FareOption> fares;

  // Keep the displayed current/original prices paired to the same seat class.
  FareOption? get lowestFare => fares.isEmpty
      ? null
      : fares.reduce((a, b) => a.amount <= b.amount ? a : b);

  double get minimumFare => lowestFare?.amount ?? 0;

  Duration? get journeyDuration {
    final arrival = arrivalAt;
    if (arrival == null || !arrival.isAfter(departureAt)) return null;
    return arrival.difference(departureAt);
  }

  // Presentation only: keep the server's arrival time unchanged.
  Duration? get roundedJourneyDuration {
    final duration = journeyDuration;
    if (duration == null) return null;
    final halfHours = (duration.inSeconds / 1800).round();
    return Duration(minutes: (halfHours < 1 ? 1 : halfHours) * 30);
  }

  int get arrivalDayOffset {
    if (journeyDuration == null) return 0;
    final arrival = arrivalAt!;
    return DateTime.utc(arrival.year, arrival.month, arrival.day)
        .difference(
          DateTime.utc(departureAt.year, departureAt.month, departureAt.day),
        )
        .inDays;
  }

  factory TravelSchedule.fromJson(Map<String, dynamic> json) {
    final busClass =
        (json['bus_class'] as Map?)?.cast<String, dynamic>() ?? const {};
    return TravelSchedule(
      id: (json['id'] as num).toInt(),
      scheduleDetailId: (json['schedule_detail_id'] as num).toInt(),
      origin: CityOption.fromJson(
        (json['origin'] as Map).cast<String, dynamic>(),
      ),
      destination: CityOption.fromJson(
        (json['destination'] as Map).cast<String, dynamic>(),
      ),
      departureAt: DateTime.parse(json['departure_at'].toString()).toLocal(),
      arrivalAt: json['arrival_at'] == null
          ? null
          : DateTime.parse(json['arrival_at'].toString()).toLocal(),
      busClassName: (busClass['name'] ?? 'Kainat Travels').toString(),
      availableSeats: (json['available_seats'] as num?)?.toInt() ?? 0,
      availableSpecialSeats:
          (json['available_special_seats'] as num?)?.toInt() ?? 0,
      totalSeats: (json['total_seats'] as num?)?.toInt() ?? 0,
      fares: ((json['fares'] as List?) ?? const [])
          .map(
            (item) =>
                FareOption.fromJson((item as Map).cast<String, dynamic>()),
          )
          .toList(),
    );
  }
}

enum SeatAvailability {
  available,
  booked,
  held,
  reserved,
  male,
  female,
  disabled,
  unavailable,
  empty,
}

class TravelSeat {
  const TravelSeat({
    required this.number,
    required this.row,
    required this.column,
    required this.status,
    required this.price,
    required this.classId,
    double? baseFare,
    this.className,
    this.type,
    this.deck,
    this.bookedGender,
    this.genderRestriction,
    this.isSpecial = false,
    this.quotaDiscount = 0,
    this.quotaDiscountPercentage = 0,
    this.fareBeforeQuotaDiscount,
  }) : baseFare = baseFare ?? price;

  final String number;
  final int row;
  final int column;
  final SeatAvailability status;
  final double price;
  final double baseFare;
  final int classId;
  final String? className;
  final String? type;
  final String? deck;
  final String? bookedGender;
  final String? genderRestriction;
  final bool isSpecial;
  final double quotaDiscount;
  final double quotaDiscountPercentage;
  final double? fareBeforeQuotaDiscount;

  bool get selectable => status == SeatAvailability.available;
  // Only a confirmed server flag and saving earn the special-fare treatment.
  bool get hasSpecialFare => selectable && isSpecial && quotaDiscount > 0;

  factory TravelSeat.fromJson(Map<String, dynamic> json) => TravelSeat(
    number: json['number'].toString(),
    row: (json['row'] as num).toInt(),
    column: (json['column'] as num).toInt(),
    status: SeatAvailability.values.firstWhere(
      (value) => value.name == json['status'],
      orElse: () => SeatAvailability.unavailable,
    ),
    price: (json['price'] as num?)?.toDouble() ?? 0,
    baseFare: (json['base_fare'] as num?)?.toDouble(),
    classId: (json['class_id'] as num?)?.toInt() ?? 0,
    className: json['class_name']?.toString(),
    type: json['type']?.toString(),
    deck: json['deck']?.toString(),
    bookedGender: json['booked_gender']?.toString(),
    genderRestriction: json['gender_restriction']?.toString(),
    isSpecial: json['is_special'] == true,
    quotaDiscount: (json['quota_discount'] as num?)?.toDouble() ?? 0,
    quotaDiscountPercentage:
        (json['quota_discount_percentage'] as num?)?.toDouble() ?? 0,
    fareBeforeQuotaDiscount: (json['fare_before_quota_discount'] as num?)
        ?.toDouble(),
  );
}

class SeatLayoutResult {
  const SeatLayoutResult({
    required this.seats,
    required this.maximumSelectable,
  });

  final List<TravelSeat> seats;
  final int maximumSelectable;

  factory SeatLayoutResult.fromJson(Map<String, dynamic> json) =>
      SeatLayoutResult(
        seats: ((json['seats'] as List?) ?? const [])
            .map(
              (item) =>
                  TravelSeat.fromJson((item as Map).cast<String, dynamic>()),
            )
            .toList(),
        maximumSelectable:
            (json['maximum_selectable_seats'] as num?)?.toInt() ?? 5,
      );
}

class PassengerDetails {
  const PassengerDetails({
    required this.seatNumber,
    required this.fullName,
    required this.cnic,
    required this.mobile,
    required this.gender,
  });

  final String seatNumber;
  final String fullName;
  final String cnic;
  final String mobile;
  final String gender;

  Map<String, dynamic> toJson() => {
    'seat_number': seatNumber,
    'full_name': fullName,
    'cnic': cnic,
    'mobile': mobile,
    'gender': gender,
  };
}

class SavedPassenger {
  const SavedPassenger({
    required this.id,
    required this.fullName,
    required this.cnic,
    required this.mobile,
    required this.gender,
  });

  final int id;
  final String fullName;
  final String cnic;
  final String mobile;
  final String gender;

  factory SavedPassenger.fromJson(Map<String, dynamic> json) => SavedPassenger(
    id: (json['id'] as num).toInt(),
    fullName: (json['full_name'] ?? '').toString(),
    cnic: (json['cnic'] ?? '').toString(),
    mobile: (json['mobile'] ?? '').toString(),
    gender: (json['gender'] ?? 'male').toString(),
  );
}

class FareQuote {
  const FareQuote({
    required this.token,
    required this.baseFare,
    required this.taxes,
    required this.fees,
    required this.discount,
    this.quotaDiscount = 0,
    this.surcharge = 0,
    this.roundingAdjustment = 0,
    required this.walletDeduction,
    this.walletPointsUsed = 0,
    required this.total,
    required this.currency,
    required this.paymentMethods,
    this.paymentEnvironment = 'live',
    this.paymentPreview = false,
  });

  final String token;
  final double baseFare;
  final double taxes;
  final double fees;
  final double discount;

  /// Included in [discount]; never subtract this from the total again.
  final double quotaDiscount;
  double get regularDiscount =>
      discount > quotaDiscount ? discount - quotaDiscount : 0;
  final double surcharge;
  final double roundingAdjustment;
  final double walletDeduction;
  final int walletPointsUsed;
  final double total;
  final String currency;
  final List<String> paymentMethods;
  final String paymentEnvironment;
  final bool paymentPreview;

  factory FareQuote.fromJson(Map<String, dynamic> json) => FareQuote(
    token: json['quote_token'].toString(),
    baseFare: (json['base_fare'] as num).toDouble(),
    taxes: (json['taxes'] as num?)?.toDouble() ?? 0,
    fees: (json['fees'] as num?)?.toDouble() ?? 0,
    discount: (json['discount'] as num?)?.toDouble() ?? 0,
    quotaDiscount: (json['quota_discount'] as num?)?.toDouble() ?? 0,
    surcharge: (json['surcharge'] as num?)?.toDouble() ?? 0,
    roundingAdjustment: (json['rounding_adjustment'] as num?)?.toDouble() ?? 0,
    walletDeduction: (json['wallet_deduction'] as num?)?.toDouble() ?? 0,
    walletPointsUsed: (json['wallet_points_used'] as num?)?.toInt() ?? 0,
    total: (json['total'] as num).toDouble(),
    currency: (json['currency'] ?? 'PKR').toString(),
    paymentEnvironment: (json['payment_environment'] as String?) ?? 'live',
    paymentPreview: json['payment_preview'] == true,
    paymentMethods: ((json['payment_methods'] as List?) ?? const [])
        .map((item) => item.toString())
        .where(isSelectablePaymentMethod)
        .toList(),
  );
}

class FleetMedia {
  const FleetMedia({
    required this.id,
    required this.title,
    required this.mediaType,
    required this.imageUrl,
    this.busClassName,
    this.placements = const ['home_carousel', 'bus_guide'],
  });

  final int id;
  final String title;
  final String mediaType;
  final String imageUrl;
  final String? busClassName;
  final List<String> placements;

  factory FleetMedia.fromJson(Map<String, dynamic> json) {
    final busClass = (json['bus_class'] as Map?)?.cast<String, dynamic>();
    return FleetMedia(
      id: (json['id'] as num).toInt(),
      title: (json['title'] ?? 'Kainat Travels').toString(),
      mediaType: (json['media_type'] ?? 'exterior').toString(),
      imageUrl: (json['image_url'] ?? '').toString(),
      busClassName: busClass?['name']?.toString(),
      placements: json['placements'] == null
          ? const ['home_carousel', 'bus_guide']
          : (json['placements'] is List
                ? (json['placements'] as List)
                      .whereType<String>()
                      .where(
                        (value) => const [
                          'home_banner',
                          'home_carousel',
                          'bus_guide',
                          'home_promotion',
                        ].contains(value),
                      )
                      .toList()
                : const []),
    );
  }
}

class LoyaltyWallet {
  const LoyaltyWallet({
    required this.active,
    required this.pointsAvailable,
    this.message,
    this.expiresAt,
    this.category,
    this.discountType,
    this.flatDiscountPerPoint = 0,
    this.percentageDiscountPerPoint = 0,
  });

  final bool active;
  final int pointsAvailable;
  final String? message;
  final String? expiresAt;
  final String? category;
  final String? discountType;
  final double flatDiscountPerPoint;
  final double percentageDiscountPerPoint;

  factory LoyaltyWallet.fromJson(Map<String, dynamic> json) {
    final card = (json['card'] as Map?)?.cast<String, dynamic>() ?? const {};
    final redemption =
        (json['redemption'] as Map?)?.cast<String, dynamic>() ?? const {};
    return LoyaltyWallet(
      active: json['active'] == true,
      pointsAvailable: (json['points_available'] as num?)?.toInt() ?? 0,
      message: json['message']?.toString(),
      expiresAt: json['expires_at']?.toString(),
      category: card['category']?.toString(),
      discountType: redemption['discount_type']?.toString(),
      flatDiscountPerPoint:
          (redemption['flat_discount_per_point'] as num?)?.toDouble() ?? 0,
      percentageDiscountPerPoint:
          (redemption['percentage_discount_per_point'] as num?)?.toDouble() ??
          0,
    );
  }

  String get redemptionLabel {
    if (!active) return message ?? 'No active loyalty card';
    if (discountType == 'percentage') {
      return '${percentageDiscountPerPoint.toStringAsFixed(0)}% discount per point';
    }
    return 'Rs. ${flatDiscountPerPoint.toStringAsFixed(0)} discount per point';
  }
}

class BookingSummary {
  const BookingSummary({
    required this.id,
    required this.reference,
    required this.status,
    required this.paymentStatus,
    required this.originName,
    required this.destinationName,
    required this.departureAt,
    required this.seats,
    required this.total,
    this.passengers = const [],
    this.qrValue,
    this.payment,
  });

  final int id;
  final String reference;
  final String status;
  final String paymentStatus;
  final String originName;
  final String destinationName;
  final DateTime departureAt;
  final List<String> seats;
  final double total;
  final List<BookingPassenger> passengers;
  final String? qrValue;
  final BookingPayment? payment;

  factory BookingSummary.fromJson(Map<String, dynamic> json) => BookingSummary(
    id: (json['id'] as num).toInt(),
    reference: json['reference'].toString(),
    status: json['status'].toString(),
    paymentStatus: (json['payment_status'] ?? 'pending').toString(),
    originName: (json['origin_name'] ?? '').toString(),
    destinationName: (json['destination_name'] ?? '').toString(),
    departureAt: DateTime.parse(json['departure_at'].toString()).toLocal(),
    seats: ((json['seats'] as List?) ?? const [])
        .map((item) => item.toString())
        .toList(),
    total: (json['total'] as num?)?.toDouble() ?? 0,
    passengers: ((json['passengers'] as List?) ?? const [])
        .map(
          (item) =>
              BookingPassenger.fromJson((item as Map).cast<String, dynamic>()),
        )
        .toList(),
    qrValue: json['qr_value']?.toString(),
    payment: json['payment'] is Map
        ? BookingPayment.fromJson(
            (json['payment'] as Map).cast<String, dynamic>(),
          )
        : null,
  );
}

class BookingPassenger {
  const BookingPassenger({
    required this.fullName,
    required this.seatNumber,
    this.gender,
  });

  final String fullName;
  final String seatNumber;
  final String? gender;

  factory BookingPassenger.fromJson(Map<String, dynamic> json) =>
      BookingPassenger(
        fullName: (json['full_name'] ?? '').toString(),
        seatNumber: (json['seat_number'] ?? '').toString(),
        gender: json['gender']?.toString(),
      );
}
