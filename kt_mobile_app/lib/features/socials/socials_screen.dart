import 'package:flutter/material.dart';
import 'package:flutter_riverpod/flutter_riverpod.dart';
import 'package:font_awesome_flutter/font_awesome_flutter.dart';
import 'package:url_launcher/url_launcher.dart';

import '../../core/theme/app_colors.dart';
import '../../core/widgets/app_widgets.dart';
import '../startup/application/startup_controller.dart';
import '../startup/domain/app_config.dart';

class SocialsScreen extends ConsumerWidget {
  const SocialsScreen({super.key});

  @override
  Widget build(BuildContext context, WidgetRef ref) {
    return Scaffold(
      appBar: AppBar(
        toolbarHeight: 70,
        titleSpacing: 20,
        title: const Text('Socials'),
      ),
      body: SafeArea(
        top: false,
        child: ref
            .watch(startupControllerProvider)
            .when(
              loading: () => const AppLoadingView(label: 'Loading links…'),
              error: (_, _) => AppStateView(
                icon: Icons.wifi_off_rounded,
                title: 'Could not load links',
                message: 'Check your connection and try again.',
                actionLabel: 'Retry',
                onAction: () => ref.invalidate(startupControllerProvider),
              ),
              data: (startup) {
                final links = startup.config.socialLinks;
                if (links.isEmpty) {
                  return const AppStateView(
                    icon: Icons.share_outlined,
                    title: 'No social links yet',
                    message:
                        'Check back for Kainat Travels profiles and app reviews.',
                  );
                }
                return Align(
                  alignment: Alignment.topCenter,
                  child: ConstrainedBox(
                    constraints: const BoxConstraints(maxWidth: 680),
                    child: ListView(
                      padding: const EdgeInsets.fromLTRB(16, 12, 16, 24),
                      children: [
                        for (final entry in links.entries)
                          Padding(
                            padding: const EdgeInsets.only(bottom: 10),
                            child: _SocialTile(
                              channel: entry.key,
                              uri: entry.value,
                            ),
                          ),
                      ],
                    ),
                  ),
                );
              },
            ),
      ),
    );
  }
}

class _SocialTile extends StatelessWidget {
  const _SocialTile({required this.channel, required this.uri});

  final SocialChannel channel;
  final Uri uri;

  Future<void> _open(BuildContext context) async {
    try {
      if (await launchUrl(uri, mode: LaunchMode.externalApplication)) return;
    } catch (_) {
      // The device may have no application available to open this URL.
    }
    if (!context.mounted) return;
    ScaffoldMessenger.of(context).showSnackBar(
      const SnackBar(
        content: Text('Could not open the link. Please try again.'),
      ),
    );
  }

  @override
  Widget build(BuildContext context) {
    final (icon, color) = switch (channel) {
      SocialChannel.facebook => (
        FontAwesomeIcons.facebook,
        const Color(0xFF1877F2),
      ),
      SocialChannel.instagram => (
        FontAwesomeIcons.instagram,
        const Color(0xFFBD2877),
      ),
      SocialChannel.youtube => (
        FontAwesomeIcons.youtube,
        const Color(0xFFC71919),
      ),
      SocialChannel.tiktok => (
        FontAwesomeIcons.tiktok,
        const Color(0xFF19191B),
      ),
      SocialChannel.appStore => (
        FontAwesomeIcons.appStoreIos,
        const Color(0xFF087AD1),
      ),
      SocialChannel.googlePlay => (
        FontAwesomeIcons.googlePlay,
        AppColors.primaryDark,
      ),
    };
    return AppCard(
      padding: EdgeInsets.zero,
      child: ListTile(
        onTap: () => _open(context),
        leading: CircleAvatar(
          backgroundColor: color.withValues(alpha: 0.09),
          child: FaIcon(icon, size: 22, color: color),
        ),
        title: Text(channel.label),
        subtitle: Text(
          uri.toString().substring('https://'.length),
          maxLines: 1,
          overflow: TextOverflow.ellipsis,
        ),
        trailing: const Icon(Icons.open_in_new_rounded, size: 18),
      ),
    );
  }
}
