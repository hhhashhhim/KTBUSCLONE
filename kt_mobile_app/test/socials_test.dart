import 'package:flutter/material.dart';
import 'package:flutter/services.dart';
import 'package:flutter_riverpod/flutter_riverpod.dart';
import 'package:flutter_test/flutter_test.dart';
import 'package:kt_mobile_app/app/router.dart';
import 'package:kt_mobile_app/features/startup/application/startup_controller.dart';
import 'package:kt_mobile_app/features/startup/domain/app_config.dart';

class _SocialStartup extends StartupController {
  _SocialStartup(this.config);
  final MobileAppConfig config;

  @override
  Future<StartupDecision> build() async =>
      StartupDecision(StartupDestination.home, config);

  void refreshLinks(List<Map<String, String>> links) {
    state = AsyncData(
      StartupDecision(
        StartupDestination.home,
        MobileAppConfig.fromJson({'social_links': links}),
      ),
    );
  }
}

void main() {
  test('legacy config and malformed destinations produce no social icons', () {
    for (final value in [
      null,
      'bad',
      [
        null,
        {'channel': 'other', 'url': 'https://example.com'},
        {'channel': 'tiktok', 'url': 'javascript:invalid'},
        {'channel': 'youtube', 'url': 'https://user@youtube.com/test'},
        {'channel': 'facebook', 'url': '/relative'},
      ],
    ]) {
      expect(
        MobileAppConfig.fromJson({'social_links': value}).socialLinks,
        isEmpty,
      );
    }
    expect(MobileAppConfig.fromJson({}).socialLinks, isEmpty);
  });

  testWidgets(
    'Socials opens enabled destinations externally and picks up portal changes',
    (tester) async {
      const instagram = 'https://www.instagram.com/example';
      const review = 'https://apps.apple.com/app/id12345?action=write-review';
      final startup = _SocialStartup(
        MobileAppConfig.fromJson({
          'features': {'notifications': true},
          'social_links': [
            {'channel': 'instagram', 'url': instagram},
            {'channel': 'app_store', 'url': review},
          ],
        }),
      );
      final calls = <MethodCall>[];
      const launcher = MethodChannel('plugins.flutter.io/url_launcher');
      final messenger =
          TestDefaultBinaryMessengerBinding.instance.defaultBinaryMessenger;
      messenger.setMockMethodCallHandler(launcher, (call) async {
        calls.add(call);
        return call.arguments['url'] == instagram;
      });
      addTearDown(() => messenger.setMockMethodCallHandler(launcher, null));
      appRouter.go('/profile');
      await tester.pumpWidget(
        ProviderScope(
          overrides: [startupControllerProvider.overrideWith(() => startup)],
          child: MaterialApp.router(routerConfig: appRouter),
        ),
      );
      await tester.pumpAndSettle();
      await tester.ensureVisible(find.text('Booking updates'));
      await tester.pumpAndSettle();
      await tester.tap(find.text('Booking updates'));
      await tester.pumpAndSettle();
      expect(find.text('Sign in to view your alerts'), findsOneWidget);
      await tester.tap(find.text('Socials'));
      await tester.pumpAndSettle();
      expect(appRouter.routeInformationProvider.value.uri.path, '/socials');
      expect(find.text('Facebook'), findsNothing);
      expect(find.text('Review on Google Play'), findsNothing);
      await tester.tap(find.text('Instagram'));
      await tester.pump();
      expect(calls.single.arguments['url'], instagram);
      expect(calls.single.arguments['useWebView'], false);
      expect(calls.single.arguments['useSafariVC'], false);
      await tester.tap(find.text('Review on the App Store'));
      await tester.pumpAndSettle();
      expect(calls.last.arguments['url'], review);
      expect(
        find.text('Could not open the link. Please try again.'),
        findsOneWidget,
      );
      startup.refreshLinks([]);
      await tester.pump();
      expect(find.text('Instagram'), findsNothing);
      expect(find.text('No social links yet'), findsOneWidget);
    },
  );
}
