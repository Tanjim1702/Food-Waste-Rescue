-- phpMyAdmin SQL Dump
-- version 5.2.1
-- https://www.phpmyadmin.net/
--
-- Host: 127.0.0.1
-- Generation Time: Nov 29, 2026 at 05:15 PM
-- Server version: 10.4.32-MariaDB
-- PHP Version: 8.0.30

SET SQL_MODE = "NO_AUTO_VALUE_ON_ZERO";
START TRANSACTION;
SET time_zone = "+00:00";


/*!40101 SET @OLD_CHARACTER_SET_CLIENT=@@CHARACTER_SET_CLIENT */;
/*!40101 SET @OLD_CHARACTER_SET_RESULTS=@@CHARACTER_SET_RESULTS */;
/*!40101 SET @OLD_COLLATION_CONNECTION=@@COLLATION_CONNECTION */;
/*!40101 SET NAMES utf8mb4 */;

--
-- Database: `food_waste_rescue`
--

-- --------------------------------------------------------

--
-- Table structure for table `app_settings`
--

CREATE TABLE `app_settings` (
  `setting_key` varchar(100) NOT NULL,
  `setting_value` text DEFAULT NULL,
  `updated_at` timestamp NOT NULL DEFAULT current_timestamp() ON UPDATE current_timestamp()
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- --------------------------------------------------------

--
-- Table structure for table `collection_requests`
--

CREATE TABLE `collection_requests` (
  `id` int(11) NOT NULL,
  `donation_id` int(11) NOT NULL,
  `receiver_id` int(11) NOT NULL,
  `quantity_requested` int(11) NOT NULL,
  `status` enum('Pending','Approved','Rejected','Cancelled','Completed') NOT NULL DEFAULT 'Pending',
  `requested_at` timestamp NOT NULL DEFAULT current_timestamp(),
  `updated_at` timestamp NOT NULL DEFAULT current_timestamp() ON UPDATE current_timestamp()
) ;

--
-- Dumping data for table `collection_requests`
--

INSERT INTO `collection_requests` (`id`, `donation_id`, `receiver_id`, `quantity_requested`, `status`, `requested_at`, `updated_at`) VALUES
(1, 6, 7, 10, 'Cancelled', '2026-11-28 08:26:20', '2026-11-29 10:52:43'),
(2, 10, 7, 2, 'Cancelled', '2026-11-28 08:31:12', '2026-11-28 12:56:44'),
(3, 10, 7, 2, 'Rejected', '2026-11-28 17:21:32', '2026-11-29 10:53:11');

-- --------------------------------------------------------

--
-- Table structure for table `conversations`
--

CREATE TABLE `conversations` (
  `id` int(11) NOT NULL,
  `request_id` int(11) NOT NULL,
  `donor_id` int(11) NOT NULL,
  `receiver_id` int(11) NOT NULL,
  `created_at` timestamp NOT NULL DEFAULT current_timestamp(),
  `updated_at` timestamp NOT NULL DEFAULT current_timestamp() ON UPDATE current_timestamp()
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

--
-- Dumping data for table `conversations`
--

INSERT INTO `conversations` (`id`, `request_id`, `donor_id`, `receiver_id`, `created_at`, `updated_at`) VALUES
(1, 3, 6, 7, '2026-11-28 17:21:32', '2026-11-29 11:16:45');

-- --------------------------------------------------------

--
-- Table structure for table `donations`
--

CREATE TABLE `donations` (
  `id` int(11) NOT NULL,
  `donor_id` int(11) DEFAULT NULL,
  `food_name` varchar(150) NOT NULL,
  `category` varchar(50) NOT NULL,
  `quantity` int(11) NOT NULL,
  `quantity_available` int(11) NOT NULL DEFAULT 0,
  `donation_type` enum('Free','Paid') NOT NULL,
  `price` decimal(10,2) DEFAULT 0.00,
  `pickup_location` varchar(255) NOT NULL,
  `donor_name` varchar(150) NOT NULL,
  `status` enum('Available','Partially Reserved','Reserved','Collected') DEFAULT 'Available',
  `is_active` tinyint(1) NOT NULL DEFAULT 1,
  `created_at` timestamp NOT NULL DEFAULT current_timestamp(),
  `image_path` varchar(255) DEFAULT NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

--
-- Dumping data for table `donations`
--

INSERT INTO `donations` (`id`, `donor_id`, `food_name`, `category`, `quantity`, `quantity_available`, `donation_type`, `price`, `pickup_location`, `donor_name`, `status`, `is_active`, `created_at`, `image_path`) VALUES
(1, NULL, 'Fresh Bread', 'bread', 20, 20, 'Free', 0.00, 'Zindabazar, Sylhet', 'Sunrise Bakery', 'Available', 1, '2026-10-27 05:19:54', NULL),
(2, NULL, 'Chicken Biryani', 'meals', 15, 15, 'Paid', 80.00, 'Amberkhana, Sylhet', 'Food Corner Restaurant', 'Available', 1, '2026-10-27 05:39:32', NULL),
(6, NULL, 'mixed vegetable rice', 'meals', 15, 15, 'Free', 0.00, 'Zindabazar, Sylhet', 'Food Corner Restaurant', 'Available', 1, '2026-10-29 05:02:45', 'images/4a9913e74ccfdb728ff8cec39fe8bb27.jpg'),
(10, 6, 'African american', 'meals', 10, 10, 'Free', 0.00, 'Zindabazar, Sylhet', 'Tanjim Hussain Sayem', 'Available', 1, '2026-11-28 08:29:56', 'images/e029b515d9a071728dbd50b644a2e7f5.jpg');

-- --------------------------------------------------------

--
-- Table structure for table `messages`
--

CREATE TABLE `messages` (
  `id` int(11) NOT NULL,
  `conversation_id` int(11) NOT NULL,
  `sender_id` int(11) NOT NULL,
  `message_text` text NOT NULL,
  `is_read` tinyint(1) NOT NULL DEFAULT 0,
  `created_at` timestamp NOT NULL DEFAULT current_timestamp()
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

--
-- Dumping data for table `messages`
--

INSERT INTO `messages` (`id`, `conversation_id`, `sender_id`, `message_text`, `is_read`, `created_at`) VALUES
(1, 1, 7, 'Hello! This is a test message.', 1, '2026-11-29 05:45:31'),
(2, 1, 7, 'hello', 1, '2026-11-29 10:46:57'),
(3, 1, 6, 'hi', 1, '2026-11-29 11:16:45');

-- --------------------------------------------------------

--
-- Table structure for table `reported-posts`
--

CREATE TABLE `reported-posts` (
  `id` int(11) NOT NULL,
  `donation_id` int(11) NOT NULL,
  `reporter_id` int(11) NOT NULL,
  `reason` varchar(100) NOT NULL,
  `description` text DEFAULT NULL,
  `status` enum('Pending','Reviewed','Action Taken','Dismissed') NOT NULL DEFAULT 'Pending',
  `admin_note` text DEFAULT NULL,
  `reviewed_by` int(11) DEFAULT NULL,
  `created_at` timestamp NOT NULL DEFAULT current_timestamp(),
  `reviewed_at` datetime DEFAULT NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- --------------------------------------------------------

--
-- Table structure for table `users`
--

CREATE TABLE `users` (
  `id` int(11) NOT NULL,
  `name` varchar(150) NOT NULL,
  `email` varchar(150) NOT NULL,
  `phone` varchar(20) NOT NULL,
  `password_hash` varchar(255) NOT NULL,
  `role` enum('Donor','Receiver','Admin') NOT NULL DEFAULT 'Receiver',
  `is_active` tinyint(1) NOT NULL DEFAULT 1,
  `organisation_type` varchar(60) DEFAULT NULL,
  `created_at` timestamp NOT NULL DEFAULT current_timestamp(),
  `profile_picture` varchar(255) DEFAULT NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

--
-- Dumping data for table `users`
--

INSERT INTO `users` (`id`, `name`, `email`, `phone`, `password_hash`, `role`, `is_active`, `organisation_type`, `created_at`, `profile_picture`) VALUES
(5, 'Tanjim Hussain Sayem 2', 'tanjimhussainsayem@gmail.com', '01628553367', '$2y$10$tDmf.akhVo7KkEQZyGE5duEhem.cK4Q6FkDbruZqXQQJWzU3M66F6', 'Donor', 1, '', '2026-11-22 15:30:17', NULL),
(6, 'Tanjim Hussain Sayem', 'tanjimhussainsayem2002@gmail.com', '01628553367', '$2y$10$jlVzBbvgj9oR4GTJbteKpOb1TU7chmPB9pJ7dbZEn8It8H3WcRnc.', 'Donor', 1, NULL, '2026-11-22 15:32:32', 'uploads/profile-pictures/donor_6_7e568330a214cdaadab754f6.jpg'),
(7, 'Tanjim Hussain', 'tanjimhussain011@gmail.com', '01628553367', '$2y$10$bv5e9Mp9ExMrp8Zn19TUpe3RyHce/8/hQfkPxlVZmsHKfhQJa7h.O', 'Receiver', 1, NULL, '2026-11-27 05:44:38', 'uploads/profile-pictures/receiver_7_08b1667b3323219e.jpg'),
(8, 'Shadow Dokja', 'tanjimhussain01@gmail.com', '01628553367', '$2y$10$3iTuaL7.aqdij7Si1PDtoOO237SyffrfjSBxQlnVI.YVdpThZFo4q', 'Admin', 1, NULL, '2026-11-29 13:11:42', NULL);

--
-- Indexes for dumped tables
--

--
-- Indexes for table `app_settings`
--
ALTER TABLE `app_settings`
  ADD PRIMARY KEY (`setting_key`);

--
-- Indexes for table `collection_requests`
--
ALTER TABLE `collection_requests`
  ADD PRIMARY KEY (`id`),
  ADD KEY `idx_requests_donation_id` (`donation_id`),
  ADD KEY `idx_requests_receiver_id` (`receiver_id`),
  ADD KEY `idx_requests_status` (`status`);

--
-- Indexes for table `conversations`
--
ALTER TABLE `conversations`
  ADD PRIMARY KEY (`id`),
  ADD UNIQUE KEY `unique_request_conversation` (`request_id`),
  ADD KEY `idx_conversation_donor` (`donor_id`),
  ADD KEY `idx_conversation_receiver` (`receiver_id`);

--
-- Indexes for table `donations`
--
ALTER TABLE `donations`
  ADD PRIMARY KEY (`id`),
  ADD KEY `idx_donations_donor_id` (`donor_id`);

--
-- Indexes for table `messages`
--
ALTER TABLE `messages`
  ADD PRIMARY KEY (`id`),
  ADD KEY `idx_message_conversation` (`conversation_id`),
  ADD KEY `idx_message_sender` (`sender_id`),
  ADD KEY `idx_message_created` (`created_at`);

--
-- Indexes for table `reported-posts`
--
ALTER TABLE `reported-posts`
  ADD PRIMARY KEY (`id`),
  ADD KEY `idx_report_donation` (`donation_id`),
  ADD KEY `idx_report_reporter` (`reporter_id`),
  ADD KEY `idx_report_status` (`status`),
  ADD KEY `idx_report_created` (`created_at`),
  ADD KEY `idx_report_reviewed_by` (`reviewed_by`);

--
-- Indexes for table `users`
--
ALTER TABLE `users`
  ADD PRIMARY KEY (`id`),
  ADD UNIQUE KEY `email` (`email`);

--
-- AUTO_INCREMENT for dumped tables
--

--
-- AUTO_INCREMENT for table `collection_requests`
--
ALTER TABLE `collection_requests`
  MODIFY `id` int(11) NOT NULL AUTO_INCREMENT;

--
-- AUTO_INCREMENT for table `conversations`
--
ALTER TABLE `conversations`
  MODIFY `id` int(11) NOT NULL AUTO_INCREMENT, AUTO_INCREMENT=2;

--
-- AUTO_INCREMENT for table `donations`
--
ALTER TABLE `donations`
  MODIFY `id` int(11) NOT NULL AUTO_INCREMENT, AUTO_INCREMENT=11;

--
-- AUTO_INCREMENT for table `messages`
--
ALTER TABLE `messages`
  MODIFY `id` int(11) NOT NULL AUTO_INCREMENT, AUTO_INCREMENT=4;

--
-- AUTO_INCREMENT for table `reported-posts`
--
ALTER TABLE `reported-posts`
  MODIFY `id` int(11) NOT NULL AUTO_INCREMENT;

--
-- AUTO_INCREMENT for table `users`
--
ALTER TABLE `users`
  MODIFY `id` int(11) NOT NULL AUTO_INCREMENT, AUTO_INCREMENT=9;

--
-- Constraints for dumped tables
--

--
-- Constraints for table `collection_requests`
--
ALTER TABLE `collection_requests`
  ADD CONSTRAINT `fk_requests_donation` FOREIGN KEY (`donation_id`) REFERENCES `donations` (`id`) ON UPDATE CASCADE,
  ADD CONSTRAINT `fk_requests_receiver` FOREIGN KEY (`receiver_id`) REFERENCES `users` (`id`) ON UPDATE CASCADE;

--
-- Constraints for table `conversations`
--
ALTER TABLE `conversations`
  ADD CONSTRAINT `fk_conversation_donor` FOREIGN KEY (`donor_id`) REFERENCES `users` (`id`),
  ADD CONSTRAINT `fk_conversation_receiver` FOREIGN KEY (`receiver_id`) REFERENCES `users` (`id`),
  ADD CONSTRAINT `fk_conversation_request` FOREIGN KEY (`request_id`) REFERENCES `collection_requests` (`id`);

--
-- Constraints for table `donations`
--
ALTER TABLE `donations`
  ADD CONSTRAINT `fk_donations_donor` FOREIGN KEY (`donor_id`) REFERENCES `users` (`id`) ON DELETE SET NULL ON UPDATE CASCADE;

--
-- Constraints for table `messages`
--
ALTER TABLE `messages`
  ADD CONSTRAINT `fk_message_conversation` FOREIGN KEY (`conversation_id`) REFERENCES `conversations` (`id`) ON DELETE CASCADE,
  ADD CONSTRAINT `fk_message_sender` FOREIGN KEY (`sender_id`) REFERENCES `users` (`id`);

--
-- Constraints for table `reported-posts`
--
ALTER TABLE `reported-posts`
  ADD CONSTRAINT `fk_reported_admin` FOREIGN KEY (`reviewed_by`) REFERENCES `users` (`id`) ON DELETE SET NULL,
  ADD CONSTRAINT `fk_reported_donation` FOREIGN KEY (`donation_id`) REFERENCES `donations` (`id`),
  ADD CONSTRAINT `fk_reported_user` FOREIGN KEY (`reporter_id`) REFERENCES `users` (`id`);
COMMIT;

/*!40101 SET CHARACTER_SET_CLIENT=@OLD_CHARACTER_SET_CLIENT */;
/*!40101 SET CHARACTER_SET_RESULTS=@OLD_CHARACTER_SET_RESULTS */;
/*!40101 SET COLLATION_CONNECTION=@OLD_COLLATION_CONNECTION */;
